<?php
/**
 * SPDX-License-Identifier: EUPL-1.2
 * License: European Union Public Licence v1.2 (EUPL-1.2)
 */

declare(strict_types=1);

namespace App\Controllers;

use App\Config\SettingsRepository;
use App\Database\Connection;
use App\Database\EbolloRichiesteRepository;
use App\Database\EntrateRepository;
use App\Database\ExternalPaymentTypeRepository;
use App\Database\PendenzaTemplateRepository;
use App\Logger;
use App\Services\Ebollo\EbolloService;
use App\Services\GovPayClientFactory;
use App\Services\ThrowableSummary;
use GuzzleHttp\Exception\BadResponseException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Psr7\Response as SlimResponse;
use Slim\Views\Twig;

/**
 * API interne usate dal frontoffice come sidecar.
 *
 * Tutti gli endpoint richiedono Bearer MASTER_TOKEN.
 * Non richiedono sessione PHP: sono API machine-to-machine tra container.
 *
 * Principio: unica fonte di verità GovPay Backoffice v1 — questo controller
 * delega a PendenzeController per tutte le operazioni GovPay, senza SDK multipli.
 */
class FrontofficeApiController
{
    public function __construct(private readonly Twig $twig)
    {
    }

    // ── Auth ─────────────────────────────────────────────────────────────────

    private function verifyMasterToken(Request $request): bool
    {
        // L'autenticazione è ora delegata a BearerTokenMiddleware a livello di routing.
        return true;
    }

    // ── Response helpers ─────────────────────────────────────────────────────

    private function jsonOk(string $message, array $extra = []): Response
    {
        return $this->jsonResponse(array_merge(['success' => true, 'message' => $message], $extra));
    }

    private function jsonError(string $message, int $status = 400): Response
    {
        $resp = $this->jsonResponse([
            'success'      => false,
            'message'      => $message,
            'error_status' => $status,
        ], 200);
        return $resp->withHeader('X-App-Error-Status', (string)$status);
    }

    private function jsonResponse(array $data, int $status = 200): Response
    {
        $resp = new SlimResponse($status);
        $resp->getBody()->write(json_encode($data, JSON_UNESCAPED_UNICODE));
        return $resp->withHeader('Content-Type', 'application/json');
    }

    protected function pendenzeController(): PendenzeController
    {
        return new PendenzeController($this->twig);
    }

    // ── Endpoint: tipologie ───────────────────────────────────────────────────

    /**
     * GET /api/frontoffice/tipologie
     * Restituisce le tipologie interne (entrate_tipologie) + esterne (tipologie_pagamento_esterne).
     */
    public function getTipologie(Request $request, Response $response): Response
    {
        if (!$this->verifyMasterToken($request)) {
            return $this->jsonError('Non autorizzato', 401);
        }

        $idDominio = (string)SettingsRepository::get('entity', 'id_dominio', '');
        if ($idDominio === '') {
            return $this->jsonError('ID_DOMINIO non configurato', 503);
        }

        try {
            $tipologie = (new EntrateRepository())->listByDominio($idDominio);
        } catch (\Throwable $e) {
            Logger::getInstance()->error('FrontofficeApi::getTipologie errore DB entrate', ['error' => $e->getMessage()]);
            $tipologie = [];
        }

        $external = [];
        try {
            $external = (new ExternalPaymentTypeRepository())->listAll();
        } catch (\Throwable $e) {
            Logger::getInstance()->warning('FrontofficeApi::getTipologie errore DB tipologie esterne', ['error' => $e->getMessage()]);
        }

        return $this->jsonOk('OK', [
            'tipologie'         => $tipologie,
            'tipologie_esterne' => $external,
            'id_dominio'        => $idDominio,
        ]);
    }

    // ── Endpoint: pendenza templates ─────────────────────────────────────────

    /**
     * GET /api/frontoffice/pendenza-templates
     */
    public function getPendenzaTemplates(Request $request, Response $response): Response
    {
        if (!$this->verifyMasterToken($request)) {
            return $this->jsonError('Non autorizzato', 401);
        }

        $idDominio = (string)SettingsRepository::get('entity', 'id_dominio', '');
        if ($idDominio === '') {
            return $this->jsonError('ID_DOMINIO non configurato', 503);
        }

        try {
            $templates = (new PendenzaTemplateRepository())->findAllByDominio($idDominio);
            return $this->jsonOk('OK', ['templates' => $templates]);
        } catch (\Throwable $e) {
            Logger::getInstance()->error('FrontofficeApi::getPendenzaTemplates errore', ['error' => $e->getMessage()]);
            return $this->jsonError('Errore interno', 500);
        }
    }

    // ── Endpoint: ricerca pendenze per CF ─────────────────────────────────────

    /**
     * GET /api/frontoffice/pendenze
     * Parametri query: cf, page, per_page, stato
     * Delega a PendenzeController::callBackofficeFindPendenze() — GovPay Backoffice v1.
     */
    public function findPendenze(Request $request, Response $response): Response
    {
        if (!$this->verifyMasterToken($request)) {
            return $this->jsonError('Non autorizzato', 401);
        }

        $params       = $request->getQueryParams();
        $cf           = trim((string)($params['cf'] ?? ''));
        $page         = max(1, (int)($params['page'] ?? 1));
        $perPage      = min(200, max(1, (int)($params['per_page'] ?? 25)));
        $stato        = trim((string)($params['stato'] ?? ''));
        $numeroAvviso = trim((string)($params['numero_avviso'] ?? ''));
        $idTipoPendenza = trim((string)($params['idTipoPendenza'] ?? ''));
        $idDominio    = (string)SettingsRepository::get('entity', 'id_dominio', '');
        $idA2A        = (string)SettingsRepository::get('entity', 'id_a2a', '');

        if ($cf === '' && $numeroAvviso === '') {
            return $this->jsonError('Parametro cf o numero_avviso mancante', 400);
        }

        $query = array_filter([
            'pagina'             => $page,
            'risultatiPerPagina' => $perPage,
            'idDominio'          => $idDominio ?: null,
            'idA2A'              => $idA2A ?: null,
            'idDebitore'         => $cf ?: null,
            'iuv'                => $numeroAvviso ?: null,
            'stato'              => $stato ?: null,
            'idTipoPendenza'     => $idTipoPendenza ?: null,
            'metadatiPaginazione'=> 'true',
        ], static fn ($v) => $v !== null && $v !== '');

        try {
            $data = $this->pendenzeController()->callBackofficeFindPendenze($query);
            return $this->jsonOk('OK', ['data' => $data]);
        } catch (\Throwable $e) {
            Logger::getInstance()->warning('FrontofficeApi::findPendenze errore', ['error' => $e->getMessage()]);
            return $this->jsonError('Errore durante la ricerca pendenze', 503);
        }
    }

    // ── Endpoint: dettaglio pendenza ─────────────────────────────────────────

    /**
     * GET /api/frontoffice/pendenze/{idPendenza}
     * Delega a PendenzeController::fetchPendenzaById() — GovPay Backoffice v1.
     * idA2A letto da SettingsRepository dentro fetchPendenzaById().
     */
    public function getPendenza(Request $request, Response $response, array $args): Response
    {
        if (!$this->verifyMasterToken($request)) {
            return $this->jsonError('Non autorizzato', 401);
        }

        $idPendenza = trim((string)($args['idPendenza'] ?? ''));
        if ($idPendenza === '') {
            return $this->jsonError('idPendenza mancante', 400);
        }

        $pendenza = $this->pendenzeController()->fetchPendenzaById($idPendenza);
        if ($pendenza === null) {
            return $this->jsonError('Pendenza non trovata', 404);
        }
        return $this->jsonOk('OK', ['pendenza' => $pendenza]);
    }

    // ── Endpoint: pendenza per avviso ─────────────────────────────────────────

    /**
     * GET /api/frontoffice/pendenze/avviso/{idDominio}/{numeroAvviso}
     * Usa GovPay\Backoffice\Api\PendenzeApi::getPendenzaByAvviso() via factory.
     */
    public function getPendenzaByAvviso(Request $request, Response $response, array $args): Response
    {
        if (!$this->verifyMasterToken($request)) {
            return $this->jsonError('Non autorizzato', 401);
        }

        $idDominio    = trim((string)($args['idDominio'] ?? ''));
        $numeroAvviso = trim((string)($args['numeroAvviso'] ?? ''));

        if ($idDominio === '' || $numeroAvviso === '') {
            return $this->jsonError('Parametri mancanti', 400);
        }

        // Usa HTTP diretto (non SDK generato): il client SDK fallisce su tipoBollo='01'.
        $pendenza = $this->pendenzeController()->fetchPendenzaByAvvisoRaw($idDominio, $numeroAvviso);
        if ($pendenza === null) {
            return $this->jsonError('Avviso non trovato', 404);
        }
        return $this->jsonOk('OK', ['pendenza' => $pendenza]);
    }

    // ── Endpoint: crea pendenza ───────────────────────────────────────────────

    /**
     * POST /api/frontoffice/pendenze
     *
     * Body JSON: {idTipoPendenza, idDominio, causale, importo, annoRiferimento,
     *             soggettoPagatore, dataValidita?, dataScadenza?, datiAllegati?,
     *             voci?       — presenti per bollo (hashDocumento calcolato dal frontoffice),
     *                           assenti per spontaneo (backoffice costruisce da DB),
     *             _notif?     — {email, anagrafica, identificativo, tipo_soggetto} per notifiche}
     *
     * Delega a PendenzeController::sendPendenzaToBackoffice() + sendCreationNotifications().
     */
    public function createPendenza(Request $request, Response $response): Response
    {
        if (!$this->verifyMasterToken($request)) {
            return $this->jsonError('Non autorizzato', 401);
        }

        $body = json_decode((string)$request->getBody(), true);
        if (!is_array($body)) {
            return $this->jsonError('Body JSON non valido', 400);
        }

        $idTipo    = trim((string)($body['idTipoPendenza'] ?? ''));
        $idDominio = trim((string)($body['idDominio'] ?? ''));
        $causale   = trim((string)($body['causale'] ?? ''));
        $importo   = is_numeric($body['importo'] ?? null) ? round((float)$body['importo'], 2) : 0.0;

        if ($idTipo === '' || $idDominio === '' || $causale === '' || $importo <= 0) {
            return $this->jsonError('Campi obbligatori mancanti: idTipoPendenza, idDominio, causale, importo', 400);
        }

        $pc = $this->pendenzeController();

        // Voci: se presenti nel body le usa (bollo: hashDocumento già calcolato dal frontoffice).
        // Assenti: PendenzeController::buildVociWithAccounting() le costruisce da DB (IBAN, contabilità, tipo_bollo).
        if (empty($body['voci'])) {
            $errors = [];
            $body['voci'] = $pc->buildVociWithAccounting(
                [['idVocePendenza' => '1', 'descrizione' => $causale, 'importo' => $importo]],
                ['idDominio' => $idDominio, 'idTipoPendenza' => $idTipo],
                null,
                $errors
            );
        }

        // Rimuove _notif dal payload prima di inviare a GovPay
        unset($body['_notif']);

        $result = $pc->sendPendenzaToBackoffice($body);

        if (!$result['success']) {
            $msg = implode('; ', $result['errors'] ?? ['Errore durante la creazione della pendenza']);
            Logger::getInstance()->error('FrontofficeApi::createPendenza errore GovPay', ['error' => $msg]);
            return $this->jsonError($msg, 422);
        }

        // Notifiche: fire-and-forget via self-POST — Apache le processa in background.
        // Non blocca la risposta anche se SMTP/App IO è offline o lento.
        $sog        = is_array($body['soggettoPagatore'] ?? null) ? $body['soggettoPagatore'] : [];
        $idPendenza = (string)($result['idPendenza'] ?? '');
        $this->fireAndForgetSelf('/api/frontoffice/notifiche-pendenza-create', [
            'idPendenza'    => $idPendenza,
            'email'         => trim((string)($sog['email'] ?? '')),
            'anagrafica'    => trim((string)($sog['anagrafica'] ?? '')),
            'identificativo'=> trim((string)($sog['identificativo'] ?? '')),
            'tipo'          => strtoupper(trim((string)($sog['tipo'] ?? 'F'))),
            'causale'       => $causale,
            'importo'       => $importo,
            'dataScadenza'  => $body['dataScadenza'] ?? null,
            'idTipoPendenza'=> $idTipo,
        ]);

        return $this->jsonOk('Pendenza creata', [
            'idPendenza' => $result['idPendenza'] ?? '',
            'response'   => $result['response'] ?? null,
        ]);
    }

    // ── Endpoint: bollo GovPay checkout (legacy) ─────────────────────────────

    /**
     * POST /api/frontoffice/bollo/govpay-checkout
     *
     * Body JSON: {idPendenza: string, returnUrl: string}
     * Il backoffice legge GOVPAY_CHECKOUT_URL e credenziali da settings.
     * Chiama POST {checkoutUrl}/pagamenti con Basic Auth/mTLS.
     *
     * Risposta: {success, location} oppure {success:false, message}
     */
    public function bolloGovpayCheckout(Request $request, Response $response): Response
    {
        if (!$this->verifyMasterToken($request)) {
            return $this->jsonError('Non autorizzato', 401);
        }

        $body = json_decode((string)$request->getBody(), true);
        if (!is_array($body)) {
            return $this->jsonError('Body JSON non valido', 400);
        }

        $idPendenza = trim((string)($body['idPendenza'] ?? ''));
        $returnUrl  = trim((string)($body['returnUrl'] ?? ''));

        if ($idPendenza === '' || $returnUrl === '') {
            return $this->jsonError('idPendenza e returnUrl obbligatori', 400);
        }

        try {
            $redirect = $this->pendenzeController()->initiateGovPayCheckout($idPendenza, $returnUrl);
            return $this->jsonOk('Checkout GovPay avviato', ['location' => $redirect]);
        } catch (\RuntimeException $e) {
            // RuntimeException = URL/configurazione mancante → 404 (non disponibile, non errore GovPay)
            Logger::getInstance()->info('FrontofficeApi::bolloGovpayCheckout non configurato', [
                'idPendenza' => $idPendenza,
                'error'      => Logger::sanitizeErrorForDisplay($e->getMessage()),
            ]);
            return $this->jsonError('GovPay checkout non configurato', 404);
        } catch (\Throwable $e) {
            Logger::getInstance()->warning('FrontofficeApi::bolloGovpayCheckout errore GovPay', [
                'idPendenza' => $idPendenza,
                'error'      => Logger::sanitizeErrorForDisplay($e->getMessage()),
            ]);
            return $this->jsonError('Al momento non riusciamo ad avviare il pagamento GovPay. Riprova più tardi.', 503);
        }
    }

    // ── Endpoint: marca da bollo @e.bollo 2.0 ────────────────────────────────

    /** Limite per IP sulla creazione (fail-closed: errore DB = rifiuto). */
    private const EBOLLO_IP_LIMIT = 3;
    private const EBOLLO_IP_WINDOW = 600;

    protected function ebolloService(): EbolloService
    {
        return new EbolloService(new EbolloRichiesteRepository());
    }

    /**
     * POST /api/frontoffice/ebollo/richieste
     *
     * Body JSON: {subjectType, fiscalCode, fullName, email, titolo, documentHash, province, cfSessione?}
     * Crea la posizione su pagopa-mbd-service v2 e ritorna {location, token}. Il frontoffice fa
     * redirect a `location` (gia' validato: https *.pagopa.it). Limiti: per IP (header X-Real-IP
     * del frontoffice), per CF e tetto giornaliero (EbolloService).
     */
    public function ebolloCreaRichiesta(Request $request, Response $response): Response
    {
        $body = json_decode((string)$request->getBody(), true);
        if (!is_array($body)) {
            return $this->jsonError('Body JSON non valido', 400);
        }
        if (!EbolloService::isV2Mode()) {
            return $this->jsonError('Marca da bollo @e.bollo 2.0 non attiva.', 404);
        }

        $ip = trim($request->getHeaderLine('X-Real-IP'));
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            $ip = 'sconosciuto';
        }
        $allowed = $this->consumeRateBucket('ebollo:ip:' . $ip, self::EBOLLO_IP_LIMIT, self::EBOLLO_IP_WINDOW);
        if ($allowed !== true) {
            return $this->jsonError('Troppe richieste. Riprova tra qualche minuto.', 429);
        }

        $cfSessione = trim((string)($body['cfSessione'] ?? ''));
        try {
            $res = $this->ebolloService()->create([
                'subjectType' => (string)($body['subjectType'] ?? ''),
                'fiscalCode' => (string)($body['fiscalCode'] ?? ''),
                'fullName' => (string)($body['fullName'] ?? ''),
                'email' => (string)($body['email'] ?? ''),
                'titolo' => (string)($body['titolo'] ?? ''),
                'documentHash' => (string)($body['documentHash'] ?? ''),
                'province' => (string)($body['province'] ?? ''),
            ], $cfSessione !== '' ? $cfSessione : null);
        } catch (\Throwable $e) {
            Logger::getInstance()->error('FrontofficeApi::ebolloCreaRichiesta errore', [
                'error' => ThrowableSummary::forDisplay($e),
            ]);
            return $this->jsonError('Al momento non riusciamo ad avviare il pagamento della marca da bollo. Riprova più tardi.', 503);
        }

        if (!$res['ok']) {
            return $this->jsonError($res['message'], $res['status']);
        }
        return $this->jsonOk('OK', ['location' => $res['checkoutRedirectUrl'], 'token' => $res['token']]);
    }

    /**
     * POST /api/frontoffice/ebollo/stato
     *
     * Body JSON: {token} (link pubblico di esito). Verifica il pagamento (al piu' una chiamata
     * pagoPA ogni 60 s per richiesta) e ritorna i soli campi mostrabili.
     */
    public function ebolloStato(Request $request, Response $response): Response
    {
        $body = json_decode((string)$request->getBody(), true);
        $token = is_array($body) ? (string)($body['token'] ?? '') : '';
        try {
            $svc = $this->ebolloService();
            $row = $svc->findByPublicToken($token);
            if ($row === null) {
                return $this->jsonError('Richiesta non trovata', 404);
            }
            $row = $svc->verify($row);
        } catch (\Throwable $e) {
            Logger::getInstance()->error('FrontofficeApi::ebolloStato errore', ['error' => ThrowableSummary::forDisplay($e)]);
            return $this->jsonError('Servizio temporaneamente non disponibile', 503);
        }
        return $this->jsonOk('OK', ['richiesta' => self::ebolloPublicRow($row, null)]);
    }

    /**
     * POST /api/frontoffice/ebollo/ricevuta
     *
     * Body JSON: {token} (link pubblico) oppure {id, cf} (area personale: cf = CF dell'utente
     * loggato, preso dalla sessione dal frontoffice). Ritorna {content (base64), type, filename}:
     * gli header di download li imposta il frontoffice (sempre attachment).
     */
    public function ebolloRicevuta(Request $request, Response $response): Response
    {
        $body = json_decode((string)$request->getBody(), true);
        if (!is_array($body)) {
            return $this->jsonError('Body JSON non valido', 400);
        }
        try {
            $svc = $this->ebolloService();
            $row = $this->ebolloFindForCaller($svc, $body);
            if ($row === null) {
                return $this->jsonError('Ricevuta non disponibile', 404);
            }
            if ($row['stato'] !== 'PAGATA') {
                $row = $svc->verify($row);
            }
        } catch (\Throwable $e) {
            Logger::getInstance()->error('FrontofficeApi::ebolloRicevuta errore', ['error' => ThrowableSummary::forDisplay($e)]);
            return $this->jsonError('Servizio temporaneamente non disponibile', 503);
        }
        $bytes = $row['ricevuta'] ?? null;
        if ($row['stato'] !== 'PAGATA' || !is_string($bytes) || $bytes === '') {
            return $this->jsonError('Ricevuta non disponibile', 404);
        }
        $type = EbolloService::sniffType($bytes);
        return $this->jsonOk('OK', [
            'content' => base64_encode($bytes),
            'type' => $type,
            'filename' => 'marca-bollo-' . preg_replace('/\D/', '', (string)$row['nav']) . '.' . EbolloService::receiptExtension($type),
        ]);
    }

    /**
     * POST /api/frontoffice/ebollo/elenco
     *
     * Body JSON: {cf} = CF dell'utente loggato (dalla sessione del frontoffice). Solo campi
     * mostrabili: mai email/nominativo (la richiesta puo' averla creata qualcun altro).
     */
    public function ebolloElenco(Request $request, Response $response): Response
    {
        $body = json_decode((string)$request->getBody(), true);
        $cf = strtoupper(trim(is_array($body) ? (string)($body['cf'] ?? '') : ''));
        if (preg_match('/^[A-Z0-9]{11,16}$/', $cf) !== 1) {
            return $this->jsonError('CF non valido', 400);
        }
        try {
            $rows = (new EbolloRichiesteRepository())->listByCf($cf, 50);
        } catch (\Throwable $e) {
            Logger::getInstance()->error('FrontofficeApi::ebolloElenco errore', ['error' => ThrowableSummary::forDisplay($e)]);
            return $this->jsonError('Servizio temporaneamente non disponibile', 503);
        }
        return $this->jsonOk('OK', ['richieste' => array_map(static fn (array $r): array => self::ebolloPublicRow($r, $cf), $rows)]);
    }

    /**
     * @param array<string,mixed> $body
     * @return array<string,mixed>|null
     */
    private function ebolloFindForCaller(EbolloService $svc, array $body): ?array
    {
        $token = (string)($body['token'] ?? '');
        if ($token !== '') {
            return $svc->findByPublicToken($token);
        }
        $id = (int)($body['id'] ?? 0);
        $cf = strtoupper(trim((string)($body['cf'] ?? '')));
        if ($id <= 0 || preg_match('/^[A-Z0-9]{11,16}$/', $cf) !== 1) {
            return null;
        }
        $row = (new EbolloRichiesteRepository())->findById($id);
        return ($row !== null && strtoupper((string)$row['cf_debitore']) === $cf) ? $row : null;
    }

    /**
     * Campi mostrabili al cittadino. Con $cf (area personale) include id e se la richiesta e'
     * stata creata da un altro utente/anonimamente.
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function ebolloPublicRow(array $row, ?string $cf): array
    {
        $out = [
            'documento_titolo' => (string)($row['documento_titolo'] ?? ''),
            'stato' => (string)($row['stato'] ?? ''),
            'nav' => (string)($row['nav'] ?? ''),
            'importo' => ((int)($row['importo_cent'] ?? 0)) / 100,
            'created_at' => (string)($row['created_at'] ?? ''),
            'pagata_at' => (string)($row['pagata_at'] ?? ''),
            'has_ricevuta' => ($row['stato'] ?? '') === 'PAGATA'
                && (array_key_exists('has_ricevuta', $row) ? (bool)$row['has_ricevuta'] : !empty($row['ricevuta'])),
        ];
        if ($cf !== null) {
            $out['id'] = (int)($row['id'] ?? 0);
            $out['creata_da_altri'] = strtoupper((string)($row['cf_sessione'] ?? '')) !== $cf;
        }
        return $out;
    }

    /**
     * Incrementa un bucket di rate limit. true = consentito, false = oltre limite, null = errore
     * (il chiamante decide fail-open/fail-closed).
     */
    private function consumeRateBucket(string $key, int $limit, int $windowSec): ?bool
    {
        $now = time();
        $threshold = $now - $windowSec;
        try {
            $pdo = Connection::getPDO();
            $stmt = $pdo->prepare(
                'INSERT INTO rate_limit_buckets (bucket_key, window_start, count) VALUES (:k, :w, 1) '
                . 'ON DUPLICATE KEY UPDATE '
                . 'count = IF(window_start < :t, 1, count + 1), '
                . 'window_start = IF(window_start < :t2, :w2, window_start)'
            );
            $stmt->execute([':k' => $key, ':w' => $now, ':w2' => $now, ':t' => $threshold, ':t2' => $threshold]);
            $sel = $pdo->prepare('SELECT count FROM rate_limit_buckets WHERE bucket_key = :k LIMIT 1');
            $sel->execute([':k' => $key]);
            $row = $sel->fetch(\PDO::FETCH_ASSOC);
            return (is_array($row) ? (int)($row['count'] ?? 0) : 0) <= $limit;
        } catch (\Throwable $e) {
            Logger::getInstance()->error('FrontofficeApi::consumeRateBucket errore', [
                'error' => Logger::sanitizeErrorForDisplay($e->getMessage()),
            ]);
            return null;
        }
    }

    // ── Endpoint: checkout carrello ──────────────────────────────────────────

    /**
     * POST /api/frontoffice/carrello/checkout
     *
     * Body JSON: {
     *   notices: [{numeroAvviso, importo, causale}],
     *   idDominio: string,
     *   returnUrls: {ok, cancel, error},
     *   emailNotice?: string
     * }
     *
     * Chiama pagoPA CheckoutEC postCarts() e ritorna la Location per il redirect.
     */
    public function checkoutCarrello(Request $request, Response $response): Response
    {
        if (!$this->verifyMasterToken($request)) {
            return $this->jsonError('Non autorizzato', 401);
        }

        if (!class_exists(\PagoPA\CheckoutEc\Api\DefaultApi::class)) {
            return $this->jsonError('Client pagoPA Checkout non disponibile', 503);
        }

        $body = json_decode((string)$request->getBody(), true);
        if (!is_array($body)) {
            return $this->jsonError('Body JSON non valido', 400);
        }

        $notices     = $body['notices'] ?? [];
        $idDominio   = trim((string)($body['idDominio'] ?? ''));
        $returnUrls  = $body['returnUrls'] ?? [];
        $emailNotice = trim((string)($body['emailNotice'] ?? ''));

        if (!is_array($notices) || empty($notices)) {
            return $this->jsonError('Nessuna pendenza nel payload', 400);
        }
        if ($idDominio === '') {
            return $this->jsonError('idDominio mancante', 400);
        }
        if (empty($returnUrls['ok']) || empty($returnUrls['cancel']) || empty($returnUrls['error'])) {
            return $this->jsonError('returnUrls incompleti', 400);
        }

        $subscriptionKey = trim((string)SettingsRepository::get('pagopa', 'checkout_subscription_key', ''));
        if ($subscriptionKey === '') {
            return $this->jsonError('Checkout pagoPA non configurato (subscription key mancante)', 503);
        }

        $config = \PagoPA\CheckoutEc\Configuration::getDefaultConfiguration();
        $host   = trim((string)SettingsRepository::get('pagopa', 'checkout_ec_base_url', ''));
        if ($host !== '') {
            $config->setHost(rtrim($host, '/'));
        }
        // Solo header: la variante query-string 'subscription-key' finisce nell'URL che Guzzle
        // riporta nel messaggio d'eccezione (→ log/Sentry in chiaro). APIM accetta entrambe.
        $config->setApiKey('Ocp-Apim-Subscription-Key', $subscriptionKey);

        $api = new \PagoPA\CheckoutEc\Api\DefaultApi(
            new \GuzzleHttp\Client(['timeout' => 15, 'connect_timeout' => 10, 'allow_redirects' => false]),
            $config
        );

        $companyName = trim((string)SettingsRepository::get('pagopa', 'checkout_company_name', ''));
        if ($companyName === '') {
            $companyName = trim((string)SettingsRepository::get('entity', 'name', 'Ente')) ?: 'Ente';
        }

        $noticeObjects = [];
        foreach (array_slice($notices, 0, 5) as $n) {
            $numeroAvviso = preg_replace('/\D+/', '', trim((string)($n['numeroAvviso'] ?? '')));
            $importoRaw   = $n['importo'] ?? null;
            $amountCents  = is_numeric($importoRaw) ? (int)round((float)$importoRaw * 100) : 0;
            $description  = trim((string)($n['causale'] ?? ''));
            if ($numeroAvviso === '' || $amountCents <= 0) {
                continue;
            }
            $notice = new \PagoPA\CheckoutEc\Model\PaymentNotice();
            $notice->setNoticeNumber($numeroAvviso);
            $notice->setFiscalCode($idDominio);
            $notice->setAmount($amountCents);
            $notice->setCompanyName($companyName);
            if ($description !== '') {
                $notice->setDescription(mb_substr($description, 0, 140));
            }
            $noticeObjects[] = $notice;
        }

        if (empty($noticeObjects)) {
            return $this->jsonError('Nessuna pendenza valida (numeroAvviso o importo mancanti)', 422);
        }

        $returnUrlsObj = new \PagoPA\CheckoutEc\Model\CartRequestReturnUrls();
        $returnUrlsObj->setReturnOkUrl((string)$returnUrls['ok']);
        $returnUrlsObj->setReturnCancelUrl((string)$returnUrls['cancel']);
        $returnUrlsObj->setReturnErrorUrl((string)$returnUrls['error']);

        $cart = new \PagoPA\CheckoutEc\Model\CartRequest();
        $cart->setPaymentNotices($noticeObjects);
        $cart->setReturnUrls($returnUrlsObj);
        if ($emailNotice !== '' && filter_var($emailNotice, FILTER_VALIDATE_EMAIL) !== false) {
            $cart->setEmailNotice($emailNotice);
        }

        try {
            [, $statusCode, $headers] = $api->postCartsWithHttpInfo($cart);

            $location = '';
            if (is_array($headers)) {
                foreach ($headers as $name => $values) {
                    if (strtolower((string)$name) !== 'location') {
                        continue;
                    }
                    $location = is_array($values) && isset($values[0]) ? trim($values[0]) : '';
                    break;
                }
            }

            if ($location === '' || $statusCode < 300 || $statusCode >= 400) {
                Logger::getInstance()->warning('FrontofficeApi::checkoutCarrello risposta inattesa pagoPA', [
                    'status' => $statusCode, 'location' => $location,
                ]);
                return $this->jsonError('Risposta inattesa da pagoPA Checkout', 503);
            }

            return $this->jsonOk('Cart creato', ['location' => $location]);
        } catch (\Throwable $e) {
            $logCtx = ['error' => Logger::sanitizeErrorForDisplay($e->getMessage())];
            // pagoPA risponde 422 quando l'avviso non è (al momento) esigibile: può
            // significare già pagato/annullato, oppure un pagamento con la stessa
            // notice ancora in corso lato Nodo dei Pagamenti (lock temporaneo, tipicamente
            // qualche minuto) — il body ProblemJson non distingue i due casi, quindi non
            // affermiamo "già pagato" con certezza. Esito di business atteso: solo log locale.
            if ($e instanceof \PagoPA\CheckoutEc\ApiException && $e->getCode() === 422) {
                Logger::getInstance()->info('FrontofficeApi::checkoutCarrello avviso non esigibile (422 pagoPA)', $logCtx);
                return $this->jsonError('Avviso non disponibile per il pagamento al momento (potrebbe essere già stato pagato, in corso di elaborazione, o annullato)', 409);
            }
            Logger::getInstance()->warning('FrontofficeApi::checkoutCarrello errore pagoPA', $logCtx);
            return $this->jsonError('Errore durante la creazione del carrello pagoPA', 503);
        }
    }

    // ── Endpoint: streaming PDF ───────────────────────────────────────────────

    /**
     * GET /api/frontoffice/ricevuta/{idDominio}/{iuv}/{ccp}
     * Delega a PendenzeController::fetchRicevutaPdfResponse() (Backoffice v1 + fallback Pendenze v2).
     */
    public function getRicevuta(Request $request, Response $response, array $args): Response
    {
        if (!$this->verifyMasterToken($request)) {
            return $this->jsonError('Non autorizzato', 401);
        }

        $idDominio = trim((string)($args['idDominio'] ?? ''));
        $iuv       = trim((string)($args['iuv'] ?? ''));
        $ccp       = trim((string)($args['ccp'] ?? ''));

        if ($idDominio === '' || $iuv === '' || $ccp === '') {
            return $this->jsonError('Parametri mancanti', 400);
        }

        try {
            $govResp  = $this->pendenzeController()->fetchRicevutaPdfResponse($idDominio, $iuv, $ccp);
            $filename = 'rt-' . preg_replace('/[^A-Za-z0-9._-]+/', '_', $iuv . '_' . $ccp) . '.pdf';
            return $this->wrapPdfResponse($govResp, $filename);
        } catch (BadResponseException $e) {
            return $this->pdfNotAvailable();
        } catch (\Throwable $e) {
            Logger::getInstance()->warning('FrontofficeApi::getRicevuta errore', [
                'idDominio' => $idDominio, 'iuv' => $iuv, 'ccp' => $ccp,
                'error'     => Logger::sanitizeErrorForDisplay($e->getMessage()),
            ]);
            return $this->jsonError('Errore durante il download della ricevuta', 503);
        }
    }

    /**
     * GET /api/frontoffice/pendenze/{idPendenza}/ricevuta
     * Risolve IUV+CCP internamente tramite buildReceiptPathLookup (stesso meccanismo backoffice UI).
     */
    public function getRicevutaByPendenza(Request $request, Response $response, array $args): Response
    {
        if (!$this->verifyMasterToken($request)) {
            return $this->jsonError('Non autorizzato', 401);
        }

        $idPendenza = trim((string)($args['idPendenza'] ?? ''));
        if ($idPendenza === '') {
            return $this->jsonError('idPendenza mancante', 400);
        }

        try {
            $govResp  = $this->pendenzeController()->fetchRicevutaPdfForPendenza($idPendenza);
            $filename = 'rt-' . preg_replace('/[^A-Za-z0-9._-]+/', '_', $idPendenza) . '.pdf';
            return $this->wrapPdfResponse($govResp, $filename);
        } catch (\Throwable $e) {
            Logger::getInstance()->warning('FrontofficeApi::getRicevutaByPendenza errore', [
                'idPendenza' => $idPendenza,
                'error'     => Logger::sanitizeErrorForDisplay($e->getMessage()),
            ]);
            return $this->jsonError('Ricevuta non disponibile', 404);
        }
    }

    /**
     * GET /api/frontoffice/avviso/{idDominio}/{numeroAvviso}
     * Delega a PendenzeController::fetchAvvisoPdfResponse() (Backoffice v1).
     */
    public function getAvvisoPdf(Request $request, Response $response, array $args): Response
    {
        if (!$this->verifyMasterToken($request)) {
            return $this->jsonError('Non autorizzato', 401);
        }

        $idDominio    = trim((string)($args['idDominio'] ?? ''));
        $numeroAvviso = trim((string)($args['numeroAvviso'] ?? ''));

        if ($idDominio === '' || $numeroAvviso === '') {
            return $this->jsonError('Parametri mancanti', 400);
        }

        try {
            $govResp  = $this->pendenzeController()->fetchAvvisoPdfResponse($idDominio, $numeroAvviso);
            $filename = 'avviso-' . $idDominio . '-' . $numeroAvviso . '.pdf';
            return $this->wrapPdfResponse($govResp, $filename);
        } catch (BadResponseException $e) {
            return $this->pdfNotAvailable();
        } catch (\Throwable $e) {
            Logger::getInstance()->warning('FrontofficeApi::getAvvisoPdf errore', [
                'idDominio'    => $idDominio,
                'numeroAvviso' => $numeroAvviso,
                'error'        => Logger::sanitizeErrorForDisplay($e->getMessage()),
            ]);
            return $this->jsonError('Errore durante il download dell\'avviso', 503);
        }
    }

    /**
     * GET /api/frontoffice/documento/{numeroDocumento}/avvisi
     * Delega a PendenzeController::fetchDocumentoPdfResponse() (Pendenze v2).
     */
    public function getDocumentoPdf(Request $request, Response $response, array $args): Response
    {
        if (!$this->verifyMasterToken($request)) {
            return $this->jsonError('Non autorizzato', 401);
        }

        $numeroDocumento = trim((string)($args['numeroDocumento'] ?? ''));
        $idDominio       = (string)SettingsRepository::get('entity', 'id_dominio', '');

        if ($numeroDocumento === '' || $idDominio === '') {
            return $this->jsonError('Parametri mancanti o ID_DOMINIO non configurato', 400);
        }

        try {
            $govResp  = $this->pendenzeController()->fetchDocumentoPdfResponse($idDominio, $numeroDocumento);
            $filename = 'avvisi-' . rawurlencode($numeroDocumento) . '.pdf';
            return $this->wrapPdfResponse($govResp, $filename);
        } catch (BadResponseException $e) {
            return $this->pdfNotAvailable();
        } catch (\Throwable $e) {
            Logger::getInstance()->warning('FrontofficeApi::getDocumentoPdf errore', [
                'numeroDocumento' => $numeroDocumento,
                'error'           => Logger::sanitizeErrorForDisplay($e->getMessage()),
            ]);
            return $this->jsonError('Errore durante il download del documento', 503);
        }
    }

    /**
     * GovPay ha risposto 4xx/5xx (BadResponseException dallo stack con http_errors della factory):
     * stessa risposta di sempre per il frontoffice, "PDF non disponibile" 404.
     */
    private function pdfNotAvailable(): Response
    {
        return $this->jsonError('PDF non disponibile', 404);
    }

    private function wrapPdfResponse(\Psr\Http\Message\ResponseInterface $govResp, string $filename): Response
    {
        if ($govResp->getStatusCode() < 200 || $govResp->getStatusCode() >= 300) {
            return $this->pdfNotAvailable();
        }
        $resp = new SlimResponse(200);
        $resp->getBody()->write((string)$govResp->getBody());
        return $resp
            ->withHeader('Content-Type', $govResp->getHeaderLine('Content-Type') ?: 'application/pdf')
            ->withHeader('Content-Disposition', 'attachment; filename="' . $filename . '"')
            ->withHeader('Cache-Control', 'no-store');
    }

    // ── Endpoint: rate limiting ──────────────────────────────────────────────

    /**
     * POST /api/frontoffice/rate-limit/check
     * Body JSON: {key: string, limit: int, window_sec?: int}
     */
    public function rateLimitCheck(Request $request, Response $response): Response
    {
        if (!$this->verifyMasterToken($request)) {
            return $this->jsonError('Non autorizzato', 401);
        }

        $body = json_decode((string)$request->getBody(), true);
        if (!is_array($body)) {
            return $this->jsonError('Body JSON non valido', 400);
        }

        $key       = substr(trim((string)($body['key'] ?? '')), 0, 190);
        $limit     = (int)($body['limit'] ?? 0);
        $windowSec = max(1, (int)($body['window_sec'] ?? 60));

        if ($key === '' || $limit <= 0) {
            return $this->jsonOk('OK', ['allowed' => true]);
        }

        try {
            $pdo = Connection::getPDO();
        } catch (\Throwable $e) {
            Logger::getInstance()->error('FrontofficeApi::rateLimitCheck DB non disponibile', [
                'error' => Logger::sanitizeErrorForDisplay($e->getMessage()),
            ]);
            if (function_exists('apcu_add') && function_exists('apcu_inc')) {
                $apcuKey = 'rl:' . md5($key);
                apcu_add($apcuKey, 0, $windowSec + 10);
                $apcuCount = (int)apcu_inc($apcuKey);
                if ($apcuCount > $limit) {
                    return $this->jsonOk('OK', ['allowed' => false, 'retry_after' => $windowSec]);
                }
            }
            return $this->jsonOk('OK', ['allowed' => true]);
        }

        $now       = time();
        $threshold = $now - $windowSec;

        try {
            $stmt = $pdo->prepare(
                'INSERT INTO rate_limit_buckets (bucket_key, window_start, count) VALUES (:k, :w, 1) '
                . 'ON DUPLICATE KEY UPDATE '
                . 'count = IF(window_start < :t, 1, count + 1), '
                . 'window_start = IF(window_start < :t2, :w2, window_start)'
            );
            $stmt->execute([':k' => $key, ':w' => $now, ':w2' => $now, ':t' => $threshold, ':t2' => $threshold]);

            $sel = $pdo->prepare('SELECT count FROM rate_limit_buckets WHERE bucket_key = :k LIMIT 1');
            $sel->execute([':k' => $key]);
            $row   = $sel->fetch(\PDO::FETCH_ASSOC);
            $count = is_array($row) ? (int)($row['count'] ?? 0) : 0;
        } catch (\Throwable $e) {
            Logger::getInstance()->error('FrontofficeApi::rateLimitCheck errore bucket', [
                'bucket' => $key,
                'error'  => Logger::sanitizeErrorForDisplay($e->getMessage()),
            ]);
            if (function_exists('apcu_add') && function_exists('apcu_inc')) {
                $apcuKey = 'rl:' . md5($key);
                apcu_add($apcuKey, 0, $windowSec + 10);
                $apcuCount = (int)apcu_inc($apcuKey);
                if ($apcuCount > $limit) {
                    return $this->jsonOk('OK', ['allowed' => false, 'retry_after' => $windowSec]);
                }
            }
            return $this->jsonOk('OK', ['allowed' => true]);
        }

        if (mt_rand(1, 100) === 1) {
            try {
                $pdo->prepare('DELETE FROM rate_limit_buckets WHERE window_start < :t')
                    ->execute([':t' => $now - max(600, $windowSec * 10)]);
            } catch (\Throwable) {
                // Best-effort garbage collection
            }
        }

        $allowed = $count <= $limit;
        return $this->jsonOk('OK', [
            'allowed'     => $allowed,
            'retry_after' => $allowed ? null : $windowSec,
        ]);
    }

    // ── Endpoint: notifiche creazione pendenza (async) ───────────────────────

    /**
     * POST /api/frontoffice/notifiche-pendenza-create
     *
     * Endpoint interno chiamato in fire-and-forget da createPendenza.
     * Body JSON: { idPendenza, email, anagrafica, identificativo, tipo, causale, importo, dataScadenza?, idTipoPendenza }
     * Delega a PendenzeController::sendCreationNotifications().
     */
    public function sendNotificheCreazionePendenza(Request $request, Response $response): Response
    {
        if (!$this->verifyMasterToken($request)) {
            return $this->jsonError('Non autorizzato', 401);
        }

        $body = json_decode((string)$request->getBody(), true);
        if (!is_array($body)) {
            return $this->jsonError('Body JSON non valido', 400);
        }

        $idPendenza    = trim((string)($body['idPendenza'] ?? ''));
        $email         = trim((string)($body['email'] ?? ''));
        $anagrafica    = trim((string)($body['anagrafica'] ?? ''));
        $identificativo = trim((string)($body['identificativo'] ?? ''));
        $tipo          = strtoupper(trim((string)($body['tipo'] ?? 'F')));

        if ($idPendenza === '') {
            return $this->jsonError('idPendenza mancante', 400);
        }

        // Il chiamante (fireAndForgetSelf) chiude dopo 1s: completare comunque l'invio.
        ignore_user_abort(true);

        try {
            $this->pendenzeController()->sendCreationNotifications(
                $idPendenza,
                $email,
                $anagrafica,
                $identificativo,
                $tipo,
                [
                    'causale'        => $body['causale'] ?? '',
                    'importo'        => $body['importo'] ?? 0,
                    'dataScadenza'   => $body['dataScadenza'] ?? null,
                    'idTipoPendenza' => $body['idTipoPendenza'] ?? '',
                ],
                $request
            );
        } catch (\Throwable $e) {
            Logger::getInstance()->warning('FrontofficeApi::sendNotificheCreazionePendenza errore', [
                'idPendenza' => $idPendenza,
                'error'      => Logger::sanitizeErrorForDisplay($e->getMessage()),
            ]);
        }

        return $this->jsonOk('Notifiche inviate');
    }

    private function fireAndForgetSelf(string $path, array $data): void
    {
        $masterToken = $_ENV['MASTER_TOKEN'] ?? getenv('MASTER_TOKEN') ?: '';
        if ($masterToken === '') {
            return;
        }

        try {
            $client = new \GuzzleHttp\Client(['connect_timeout' => 1.0, 'timeout' => 1.0]);
            $client->post('http://127.0.0.1' . $path, [
                'headers' => [
                    'Authorization' => 'Bearer ' . $masterToken,
                    'Content-Type'  => 'application/json',
                    'Connection'    => 'close',
                ],
                'body' => (string)json_encode($data, JSON_UNESCAPED_UNICODE),
            ]);
        } catch (\GuzzleHttp\Exception\NetworkTimeoutException | \GuzzleHttp\Exception\ResponseTimeoutException $e) {
            // Timeout (cURL 28) a connessione stabilita = richiesta consegnata, il target
            // continua da solo (ignore_user_abort): e' il comportamento atteso, non un errore.
            // Guzzle 8: il timeout in fase di connessione e' ConnectTimeoutException (ramo sotto).
            Logger::getInstance()->info('FrontofficeApi::fireAndForgetSelf detached', ['path' => $path]);
        } catch (\Throwable $e) {
            Logger::getInstance()->warning('FrontofficeApi::fireAndForgetSelf failed', [
                'path'  => $path,
                'error' => Logger::sanitizeErrorForDisplay($e->getMessage()),
            ]);
        }
    }

    // ── Endpoint: aggiunta notifica a pendenza GovPay ─────────────────────────

    /**
     * POST /api/frontoffice/pendenze/{idPendenza}/notifiche
     *
     * Body JSON: { timestamp?, tipo?, canale?, destinatario?, esito?, message_id?, errore? }
     * Delega a PendenzeController::addNotificationToPendenza() — usa makeHttpClient() con TLS+auth.
     */
    public function addNotificaToPendenza(Request $request, Response $response, array $args): Response
    {
        if (!$this->verifyMasterToken($request)) {
            return $this->jsonError('Non autorizzato', 401);
        }

        $idPendenza = trim((string)($args['idPendenza'] ?? ''));
        if ($idPendenza === '') {
            return $this->jsonError('idPendenza obbligatorio', 400);
        }

        $notificationData = json_decode((string)$request->getBody(), true);
        if (!is_array($notificationData)) {
            return $this->jsonError('Body JSON non valido', 400);
        }

        $updated = $this->pendenzeController()->addNotificationToPendenza($idPendenza, $notificationData);
        return $this->jsonOk($updated ? 'Notifica aggiunta' : 'Notifica non salvata', ['updated' => $updated]);
    }

    /**
     * GET /api/frontoffice/govpay-status
     * Controlla la connettività con GovPay (con cache di 30 secondi).
     */
    public function getGovpayStatus(Request $request, Response $response): Response
    {
        $res = GovPayClientFactory::checkGovPayStatusCached(30);
        return $this->jsonResponse([
            'success' => true,
            'status'  => $res['online'] ? 'online' : 'offline',
            'error'   => $res['error'],
        ]);
    }
}

