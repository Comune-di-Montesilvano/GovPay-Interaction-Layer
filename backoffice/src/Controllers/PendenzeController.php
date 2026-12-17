<?php
/**
 * SPDX-License-Identifier: EUPL-1.2
 * License: European Union Public Licence v1.2 (EUPL-1.2)
 */

declare(strict_types=1);

namespace App\Controllers;

use App\Config\SettingsRepository;
use App\Database\EntrateRepository;
use App\Logger;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\NetworkException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\ResponseException;
use GuzzleHttp\Middleware;
use GovPay\Backoffice\Api\PendenzeApi as BackofficePendenzeApi;
use GovPay\Backoffice\Configuration as BackofficeConfiguration;
use GovPay\Backoffice\Model\StatoPendenza;
use GovPay\Pendenze\Api\PendenzeApi;
use Psr\Http\Message\RequestInterface as HttpRequest;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;
use App\Services\GovPayClientFactory;
use App\Services\ValidationService;

class PendenzeController
{
    /** Timeout (s) della PUT di creazione/aggiornamento pendenza in sendPendenzaToBackoffice. */
    public const CREATE_PUT_TIMEOUT = 90;

    public function __construct(private readonly Twig $twig)
    {
    }


    /**
     * Gestisce la creazione di una nuova pendenza inviata dal form.
     */
    public function create(Request $request, Response $response): Response
    {
        $this->exposeCurrentUser();

    $params = (array)($request->getParsedBody() ?? []);
    $errors = [];
    $warnings = [];
        $giorniValiditaTemplate = $this->parseOptionalPositiveDays($params['giorniValiditaTemplate'] ?? null, 'Giorni validita template', $errors);
        $giorniScadenzaTemplate = $this->parseOptionalPositiveDays($params['giorniScadenzaTemplate'] ?? null, 'Giorni scadenza template', $errors);
        $dataValidita = trim((string)($params['dataValidita'] ?? ''));
        $dataScadenza = trim((string)($params['dataScadenza'] ?? ''));

        // idA2A: deve essere preso esclusivamente dalla variabile d'ambiente
        $idA2A = SettingsRepository::get('entity', 'id_a2a', '');
        if ($idA2A === '') {
            $errors[] = 'Variabile di ambiente ID_A2A non impostata';
        }

        // Campi principali
        $idTipo = trim((string)($params['idTipoPendenza'] ?? ''));
        $causale = trim((string)($params['causale'] ?? ''));
        $importoRaw = $params['importo'] ?? '';
        $anno = $params['annoRiferimento'] ?? null;

        if ($idTipo === '') {
            $errors[] = 'Tipologia pendenza obbligatoria';
        }
        if ($causale === '') {
            $errors[] = 'Causale obbligatoria';
        } elseif (!ValidationService::validateCausaleLength($causale)) {
            $errors[] = 'La causale supera i 140 caratteri consentiti';
        }
        if ($importoRaw === '' || !is_numeric(str_replace(',', '.', (string)$importoRaw))) {
            $errors[] = 'Importo non valido';
        }
        $importo = (float)str_replace(',', '.', (string)$importoRaw);
        if ($anno === null || !is_numeric((string)$anno)) {
            $errors[] = 'Anno di riferimento non valido';
        } else {
            $anno = (int)$anno;
        }

        if ($dataValidita !== '' && !$this->isValidIsoDate($dataValidita)) {
            $errors[] = 'Data validita non valida';
        }
        if ($dataScadenza !== '' && !$this->isValidIsoDate($dataScadenza)) {
            $errors[] = 'Data scadenza non valida';
        }
        if ($dataValidita === '' && $giorniValiditaTemplate !== null) {
            $dataValidita = $this->formatDateFromTodayOffset($giorniValiditaTemplate);
            $params['dataValidita'] = $dataValidita;
        }
        // Override manuale: se dataScadenza e' valorizzata manualmente, non viene sovrascritta.
        if ($dataScadenza === '' && $giorniScadenzaTemplate !== null) {
            $dataScadenza = $this->formatDateFromTodayOffset($giorniScadenzaTemplate);
            $params['dataScadenza'] = $dataScadenza;
        }
        if ($dataValidita !== '' && $dataScadenza !== '' && strcmp($dataScadenza, $dataValidita) < 0) {
            $errors[] = 'La data scadenza non puo essere precedente alla data validita';
        }

        // Soggetto
        $sog = $params['soggettoPagatore'] ?? [];
        if (!is_array($sog)) $sog = [];
        $tipoSog = strtoupper((string)($sog['tipo'] ?? 'F'));
        if (!in_array($tipoSog, ['F', 'G'], true)) {
            $errors[] = 'Tipo soggetto non valido';
        }
    $identificativo = strtoupper(trim((string)($sog['identificativo'] ?? '')));
    $anagrafica = strtoupper(trim((string)($sog['anagrafica'] ?? '')));
    $nome = strtoupper(trim((string)($sog['nome'] ?? '')));
        $email = trim((string)($sog['email'] ?? ''));
        if ($identificativo === '') $errors[] = 'Codice fiscale / Partita IVA obbligatorio';
        if ($anagrafica === '') $errors[] = ($tipoSog === 'F') ? 'Cognome obbligatorio' : 'Ragione sociale obbligatoria';
        // Validazioni specifiche CF/P.IVA secondo tipo soggetto
        if ($identificativo !== '') {
            if ($tipoSog === 'F') {
                $res = ValidationService::validateCodiceFiscale($identificativo, $nome, $anagrafica);
                if (!$res['format_ok'] || !$res['check_ok']) {
                    $errors[] = $res['message'] ?? 'Codice fiscale non valido';
                } elseif (!$res['name_match']) {
                    $errors[] = $res['message'] ?? 'Codice fiscale non coerente con nome e cognome indicati';
                }
            } elseif ($tipoSog === 'G') {
                $res = ValidationService::validatePartitaIva($identificativo);
                if (!$res['valid']) {
                    $errors[] = $res['message'] ?? 'Partita IVA non valida';
                }
            }
        }

        // Voci
        $vociRaw = $params['voci'] ?? [];
        $voci = [];
        if (!is_array($vociRaw) || count($vociRaw) === 0) {
            // Crea una voce di default
            $voci[] = [
                'idVocePendenza' => '1',
                'descrizione' => $causale,
                'importo' => $importo,
            ];
        } else {
            $sum = 0.0;
            foreach ($vociRaw as $k => $vr) {
                $idV = trim((string)($vr['idVocePendenza'] ?? ''));
                $desc = trim((string)($vr['descrizione'] ?? ''));
                $impRaw = $vr['importo'] ?? '';
                if ($idV === '') $errors[] = "ID voce mancante per voce #{$k}";
                if ($desc === '') $errors[] = "Descrizione voce mancante per voce #{$k}";
                if ($impRaw === '' || !is_numeric(str_replace(',', '.', (string)$impRaw))) {
                    $errors[] = "Importo voce non valido per voce #{$k}";
                    $imp = 0.0;
                } else {
                    $imp = (float)str_replace(',', '.', (string)$impRaw);
                }
                $sum += $imp;
                $voci[] = ['idVocePendenza' => $idV, 'descrizione' => $desc, 'importo' => $imp];
            }
            // Se la somma delle voci non corrisponde all'importo principale, proviamo a riallineare la prima voce
            if (abs($sum - $importo) > 0.001) {
                if (count($voci) >= 1) {
                    $other = $sum - $voci[0]['importo'];
                    $voci[0]['importo'] = max(0.0, $importo - $other);
                    $sum = 0.0; foreach ($voci as $vv) $sum += $vv['importo'];
                    if (abs($sum - $importo) > 0.001) {
                        $errors[] = 'La somma delle voci non corrisponde all\'importo totale';
                    }
                } else {
                    $errors[] = 'La somma delle voci non corrisponde all\'importo totale';
                }
            }
        }

        // Se abbiamo errori: ricarichiamo il form con i valori precedenti
        if ($errors) {
            $idDominio = SettingsRepository::get('entity', 'id_dominio', '');
            $tipologie = [];
            if ($idDominio) {
                try {
                    $repo = new EntrateRepository();
                    $tipologie = $repo->listAbilitateByDominioForUser($idDominio, (int)($_SESSION['user']['id'] ?? 0), (string)($_SESSION['user']['role'] ?? 'user'));
                } catch (\Throwable $e) {
                    // ignore
                }
            }
            $tipologie = array_values(array_filter($tipologie, static fn($t) => empty($t['tipo_bollo'])));
            $templates = [];
            if ($idDominio && isset($_SESSION['user']['id'])) {
                try {
                    $templateRepo = new \App\Database\PendenzaTemplateRepository();
                    $templates = $templateRepo->findAllByDominioForUser($idDominio, (int)$_SESSION['user']['id']);
                } catch (\Throwable $e) {}
            }
            return $this->twig->render($response, 'pendenze/inserimento.html.twig', [
                'errors' => $errors,
                'warnings' => $warnings,
                'old' => $params,
                'tipologie_pendenze' => $tipologie,
                'pendenza_templates' => $templates,
                'id_dominio' => $idDominio,
                'id_a2a' => $idA2A,
                'default_anno' => (int)date('Y'),
            ]);
        }

        // Costruzione payload
        $payload = [
            'idTipoPendenza' => $idTipo,
            'idDominio' => $params['idDominio'] ?? (SettingsRepository::get('entity', 'id_dominio', '')),
            'causale' => $causale,
            'importo' => $importo,
            'annoRiferimento' => $anno,
            'soggettoPagatore' => [
                'tipo' => $tipoSog,
                'identificativo' => $identificativo,
                'anagrafica' => $anagrafica,
            ],
            'voci' => $voci,
        ];
        // Il Backoffice si aspetta il campo 'anagrafica' come nome e cognome insieme;
        // non inviare il campo 'nome' separato (causa UnrecognizedPropertyException).
        if ($tipoSog === 'F') {
            // Combina nome + cognome (se fornito) rispettando il formato 'Nome Cognome'
            $full = trim(((string)$nome !== '' ? ((string)$nome . ' ') : '') . (string)$anagrafica);
            $payload['soggettoPagatore']['anagrafica'] = $full !== '' ? $full : $anagrafica;
        } else {
            $payload['soggettoPagatore']['anagrafica'] = $anagrafica;
        }
        if (!empty($email)) {
            $payload['soggettoPagatore']['email'] = $email;
        }
        // Aggiorna l'identificativo normalizzato
        if ($identificativo !== '') {
            $payload['soggettoPagatore']['identificativo'] = $identificativo;
        }
        if ($dataValidita !== '') $payload['dataValidita'] = $dataValidita;
        if ($dataScadenza !== '') $payload['dataScadenza'] = $dataScadenza;
        foreach (['direzione', 'divisione', 'cartellaPagamento'] as $f) {
            if (!empty($params[$f])) $payload[$f] = $params[$f];
        }

        // Se il client ha fornito un 'documento' (es. per rateizzazione) lo includiamo
        if (!empty($params['documento']) && is_array($params['documento'])) {
            $payload['documento'] = $params['documento'];
        }
        // Includiamo anche eventuali proprieta' o allegati se forniti
        if (!empty($params['proprieta']) && is_array($params['proprieta'])) {
            $payload['proprieta'] = $params['proprieta'];
        }
        if (!empty($params['allegati']) && is_array($params['allegati'])) {
            $payload['allegati'] = $params['allegati'];
        }

        // Inject operator and source information
        $payload['datiAllegati']['operatore'] = self::getCurrentOperatorString();
        $payload['datiAllegati']['sorgente'] = 'GIL-Backoffice';

        // Costruisce le voci applicando la stessa logica usata anche in fase di modifica
        $accountingParams = $params;
        if (!isset($accountingParams['idDominio'])) {
            $accountingParams['idDominio'] = $payload['idDominio'] ?? ($params['idDominio'] ?? (SettingsRepository::get('entity', 'id_dominio', '')));
        }
        if (!isset($accountingParams['idTipoPendenza'])) {
            $accountingParams['idTipoPendenza'] = $payload['idTipoPendenza'];
        }
        $payload['voci'] = $this->buildVociWithAccounting($voci, $accountingParams, null, $errors, $warnings);

        if ($errors) {
            $idDominio = SettingsRepository::get('entity', 'id_dominio', '');
            $tipologie = [];
            if ($idDominio) {
                try {
                    $repo = new EntrateRepository();
                    $tipologie = $repo->listAbilitateByDominioForUser($idDominio, (int)($_SESSION['user']['id'] ?? 0), (string)($_SESSION['user']['role'] ?? 'user'));
                } catch (\Throwable $e) {}
            }
            $tipologie = array_values(array_filter($tipologie, static fn($t) => empty($t['tipo_bollo'])));
            $templates = [];
            if ($idDominio && isset($_SESSION['user']['id'])) {
                try {
                    $templateRepo = new \App\Database\PendenzaTemplateRepository();
                    $templates = $templateRepo->findAllByDominioForUser($idDominio, (int)$_SESSION['user']['id']);
                } catch (\Throwable $e) {}
            }
            return $this->twig->render($response, 'pendenze/inserimento.html.twig', [
                'errors' => $errors,
                'warnings' => $warnings,
                'old' => $params,
                'tipologie_pendenze' => $tipologie,
                'pendenza_templates' => $templates,
                'id_dominio' => $idDominio,
                'id_a2a' => $idA2A,
                'default_anno' => (int)date('Y'),
            ]);
        }

        // (La costruzione delle voci è stata gestita dall'helper buildVociWithAccounting)

        // Invio al Backoffice
        $backofficeUrl = SettingsRepository::get('govpay', 'backoffice_url', '');
        if (empty($backofficeUrl)) {
            $errors[] = 'Variabile GOVPAY_BACKOFFICE_URL non impostata';
            $idDominio = SettingsRepository::get('entity', 'id_dominio', '');
            $tipologie = [];
            if ($idDominio) {
                try {
                    $repo = new EntrateRepository();
                    $tipologie = $repo->listAbilitateByDominioForUser($idDominio, (int)($_SESSION['user']['id'] ?? 0), (string)($_SESSION['user']['role'] ?? 'user'));
                } catch (\Throwable $e) {}
            }
            $tipologie = array_values(array_filter($tipologie, static fn($t) => empty($t['tipo_bollo'])));
            $templates = [];
            if ($idDominio && isset($_SESSION['user']['id'])) {
                try {
                    $templateRepo = new \App\Database\PendenzaTemplateRepository();
                    $templates = $templateRepo->findAllByDominioForUser($idDominio, (int)$_SESSION['user']['id']);
                } catch (\Throwable $e) {}
            }
                return $this->twig->render($response, 'pendenze/inserimento.html.twig', [
                    'errors' => $errors,
                    'warnings' => $warnings,
                    'old' => $params,
                    'tipologie_pendenze' => $tipologie,
                    'pendenza_templates' => $templates,
                    'id_dominio' => $idDominio,
                    'default_anno' => (int)date('Y'),
                ]);
        }

        $guzzleOptions = [];
        $authMethod = SettingsRepository::get('govpay', 'authentication_method', '');
        if (in_array(strtolower($authMethod), ['ssl', 'sslheader'], true)) {
            $cert    = SettingsRepository::get('govpay', 'tls_cert_path', '');
            $key     = SettingsRepository::get('govpay', 'tls_key_path', '');
            $keyPass = SettingsRepository::get('govpay', 'tls_key_password');
            if (!empty($cert) && !empty($key)) {
                $guzzleOptions['cert'] = $cert;
                $guzzleOptions['ssl_key'] = $keyPass ? [$key, $keyPass] : $key;
            } else {
                $errors[] = 'mTLS abilitato ma tls_cert_path/tls_key_path non configurati';
                $idDominio = SettingsRepository::get('entity', 'id_dominio', '');
                $tipologie = [];
                if ($idDominio) {
                    try {
                        $repo = new EntrateRepository();
                        $tipologie = $repo->listAbilitateByDominioForUser($idDominio, (int)($_SESSION['user']['id'] ?? 0), (string)($_SESSION['user']['role'] ?? 'user'));
                    } catch (\Throwable $e) {}
                }
                $tipologie = array_values(array_filter($tipologie, static fn($t) => empty($t['tipo_bollo'])));
                $templates = [];
                if ($idDominio && isset($_SESSION['user']['id'])) {
                    try {
                        $templateRepo = new \App\Database\PendenzaTemplateRepository();
                        $templates = $templateRepo->findAllByDominioForUser($idDominio, (int)$_SESSION['user']['id']);
                    } catch (\Throwable $e) {}
                }
                return $this->twig->render($response, 'pendenze/inserimento.html.twig', [
                    'errors' => $errors,
                    'warnings' => $warnings,
                    'old' => $params,
                    'tipologie_pendenze' => $tipologie,
                    'pendenza_templates' => $templates,
                    'id_dominio' => $idDominio,
                    'id_a2a' => $idA2A,
                    'default_anno' => (int)date('Y'),
                ]);
            }
        }

        // Invia al Backoffice tramite helper
        $idPendenzaRaw = trim((string)($params['idPendenza'] ?? '')) ?: null;
        $sendResult = $this->sendPendenzaToBackoffice($payload, $idPendenzaRaw);
        if ($sendResult['success']) {
            // Mostra eventuali avvisi di sanitizzazione prima del messaggio di successo
            if (!empty($warnings)) {
                foreach ($warnings as $w) {
                    $_SESSION['flash'][] = ['type' => 'warning', 'text' => $w];
                }
            }
            
            $newId = $sendResult['idPendenza'] ?? null;
            $responsePayload = is_array($sendResult['response'] ?? null) ? $sendResult['response'] : [];
            $fetchedPendenza = null;
            [$iuvFromResponse, $numeroAvvisoFromResponse] = $this->extractIuvAndNumeroAvviso($responsePayload);
            if (($iuvFromResponse === '' || $numeroAvvisoFromResponse === '') && is_string($newId) && $newId !== '') {
                $fetchedPendenza = $this->fetchPendenzaById($newId);
                if (is_array($fetchedPendenza)) {
                    [$fetchedIuv, $fetchedNumeroAvviso] = $this->extractIuvAndNumeroAvviso($fetchedPendenza);
                    if ($iuvFromResponse === '') {
                        $iuvFromResponse = $fetchedIuv;
                    }
                    if ($numeroAvvisoFromResponse === '') {
                        $numeroAvvisoFromResponse = $fetchedNumeroAvviso;
                    }
                }
            }
            
            // Notifiche email + App IO
            $notifResult = $this->sendCreationNotifications(
                (string)($newId ?? ''),
                $email,
                $anagrafica,
                $identificativo,
                $tipoSog,
                [
                    'causale'         => $causale,
                    'importo'         => $importo,
                    'iuv'             => $iuvFromResponse,
                    'numeroAvviso'    => $numeroAvvisoFromResponse,
                    'dataScadenza'    => $params['dataScadenza'] ?? null,
                    'idTipoPendenza'  => $idTipo,
                ],
                $request
            );
            if ($notifResult['email'] === 'OK') {
                $_SESSION['flash'][] = ['type' => 'info', 'text' => 'Email di notifica inviata al cittadino'];
            } elseif ($notifResult['email'] === 'error') {
                $_SESSION['flash'][] = ['type' => 'warning', 'text' => 'Email non inviata: errore durante l\'invio'];
            }
            if ($notifResult['app_io'] === 'OK') {
                $_SESSION['flash'][] = ['type' => 'info', 'text' => 'Messaggio App IO inviato al cittadino'];
            } elseif ($notifResult['app_io'] === 'error') {
                $_SESSION['flash'][] = ['type' => 'warning', 'text' => 'Messaggio App IO non inviato'];
            }
            
            $_SESSION['flash'][] = ['type' => 'success', 'text' => 'Pendenza creata con successo'];
            if ($newId) {
                $base = '/pendenze/dettaglio/' . rawurlencode((string)$newId);
                $query = ['from' => 'insert'];
                if (!empty($params['return'])) {
                    $query['return'] = $params['return'];
                }
                $location = $base . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
                return $response->withHeader('Location', $location)->withStatus(302);
            }
            return $response->withHeader('Location', '/pendenze/ricerca')->withStatus(302);
        }
        // Se l'invio fallisce, copia gli errori restituiti
        foreach ($sendResult['errors'] as $e) {
            $errors[] = $e;
        }

        // In caso di errore durante l'invio, ricarichiamo il form con gli errori
        $idDominio = SettingsRepository::get('entity', 'id_dominio', '');
        $tipologie = [];
        if ($idDominio) {
            try {
                $repo = new EntrateRepository();
                $tipologie = $repo->listAbilitateByDominioForUser($idDominio, (int)($_SESSION['user']['id'] ?? 0), (string)($_SESSION['user']['role'] ?? 'user'));
            } catch (\Throwable $e) {}
        }
            $templates = [];
            if ($idDominio && isset($_SESSION['user']['id'])) {
                try {
                    $templateRepo = new \App\Database\PendenzaTemplateRepository();
                    $templates = $templateRepo->findAllByDominioForUser($idDominio, (int)$_SESSION['user']['id']);
                } catch (\Throwable $e) {}
            }
            return $this->twig->render($response, 'pendenze/inserimento.html.twig', [
                'errors' => $errors,
                'warnings' => $warnings,
                'old' => $params,
                'tipologie_pendenze' => $tipologie,
                'pendenza_templates' => $templates,
                'id_dominio' => $idDominio,
                'id_a2a' => $idA2A,
                'default_anno' => (int)date('Y'),
            ]);
    }

    public function search(Request $request, Response $response): Response
    {
        if (session_status() !== PHP_SESSION_ACTIVE) @session_start();

        $sessionKey = 'pendenze_last_search';
        $sessionContext = $_SESSION[$sessionKey] ?? null;

        $params = $request->getQueryParams();
        $resetRequested = array_key_exists('reset', $params);
        if ($resetRequested) {
            unset($_SESSION[$sessionKey], $_SESSION['pendenze_last_highlight']);
            unset($params['reset']);
            $sessionContext = null;
        }

        $paramsWithoutHighlight = $params;
        unset($paramsWithoutHighlight['highlight']);
        $hasExplicitSearch = isset($params['q']) && trim((string)$params['q']) !== '';

        if (!$hasExplicitSearch) {
            $hasAnyFilter = false;
            foreach ($paramsWithoutHighlight as $value) {
                if ($value !== null && $value !== '') {
                    $hasAnyFilter = true;
                    break;
                }
            }

            if (!$hasAnyFilter && $sessionContext && isset($sessionContext['query_params'])) {
                $params = $sessionContext['query_params'];
                $hasExplicitSearch = true;
            } elseif ($hasAnyFilter) {
                $params['q'] = '1';
                $hasExplicitSearch = true;
            }
        }

        $errors = [];
        $queryMade = false;
        $results = null;
        $numPagine = null;
        $numRisultati = null;
        $prevUrl = null;
        $nextUrl = null;

        $envIdDominio = (string)(SettingsRepository::get('entity', 'id_dominio', ''));
        $envIdA2A = (string)(SettingsRepository::get('entity', 'id_a2a', ''));
        $ordinamentoParam = isset($params['ordinamento']) ? (string)$params['ordinamento'] : '-dataCaricamento';

        $filters = [
            'q' => $hasExplicitSearch ? '1' : null,
            'pagina' => max(1, (int)($params['pagina'] ?? 1)),
            'risultatiPerPagina' => min(200, max(1, (int)($params['risultatiPerPagina'] ?? 25))),
            'ordinamento' => $ordinamentoParam,
            'idDominio' => (string)($params['idDominio'] ?? $envIdDominio),
            'idA2A' => (string)($params['idA2A'] ?? $envIdA2A),
            'idPendenza' => (string)($params['idPendenza'] ?? ''),
            'idDebitore' => (string)($params['idDebitore'] ?? ''),
            'stato' => (string)($params['stato'] ?? ''),
            'idPagamento' => (string)($params['idPagamento'] ?? ''),
            'dataDa' => (string)($params['dataDa'] ?? ''),
            'dataA' => (string)($params['dataA'] ?? ''),
            'direzione' => (string)($params['direzione'] ?? ''),
            'divisione' => (string)($params['divisione'] ?? ''),
            'iuv' => (string)($params['iuv'] ?? ''),
            'tipologiaPendenza' => (string)($params['tipologiaPendenza'] ?? ''),
        ];

        $idDominio = $filters['idDominio'];
        $tipologie = [];
        if ($idDominio !== '') {
            try {
                $repo = new EntrateRepository();
                $tipologie = $repo->listAbilitateByDominioForUser($idDominio, (int)($_SESSION['user']['id'] ?? 0), (string)($_SESSION['user']['role'] ?? 'user'));
            } catch (\Throwable $e) {
                $tipologie = [];
            }
        }

        $allowedStates = class_exists(StatoPendenza::class)
            ? StatoPendenza::getAllowableEnumValues()
            : [];

        $validFields = ['dataCaricamento', 'dataValidita', 'dataScadenza', 'stato'];

        $normalizeOrder = static function (string $value, array $allowedFields): string {
            $value = trim($value);
            $direction = null;
            if ($value !== '') {
                $first = $value[0];
                if ($first === '+' || $first === '-') {
                    $direction = $first;
                    $value = substr($value, 1);
                }
            }
            $field = ltrim($value, '+-');
            if ($field === '' || !in_array($field, $allowedFields, true)) {
                $field = 'dataCaricamento';
            }
            if ($direction === null) {
                $direction = '+';
            }
            return $direction . $field;
        };

        $filters['ordinamento'] = $normalizeOrder((string)$filters['ordinamento'], $validFields);

        if ($filters['stato'] !== '' && !in_array($filters['stato'], $allowedStates, true)) {
            $errors[] = 'Valore "stato" non valido';
            $filters['stato'] = '';
        }

        if ($filters['q'] !== null) {
            $queryMade = true;
            $backofficeUrl = SettingsRepository::get('govpay', 'backoffice_url', '');
            if (!class_exists(BackofficePendenzeApi::class)) {
                $errors[] = 'Client Backoffice non disponibile (namespace GovPay\\Backoffice)';
            } elseif ($backofficeUrl === '') {
                $errors[] = 'Variabile GOVPAY_BACKOFFICE_URL non impostata';
            } else {
                try {
                    $config = new BackofficeConfiguration();
                    $config->setHost(rtrim($backofficeUrl, '/'));

                    $username = SettingsRepository::get('govpay', 'user', '');
                    $password = SettingsRepository::get('govpay', 'password', '');
                    if ($username !== '' && $password !== '') {
                        $config->setUsername($username);
                        $config->setPassword($password);
                    }

                    $guzzleOptions = [];
                    $authMethod = SettingsRepository::get('govpay', 'authentication_method', '');
                    if (in_array(strtolower($authMethod), ['ssl', 'sslheader'], true)) {
                        $cert = SettingsRepository::get('govpay', 'tls_cert_path', '');
                        $key = SettingsRepository::get('govpay', 'tls_key_path', '');
                        $keyPass = SettingsRepository::get('govpay', 'tls_key_password') ?: null;
                        if (!empty($cert) && !empty($key)) {
                            $guzzleOptions['cert'] = $cert;
                            $guzzleOptions['ssl_key'] = $keyPass ? [$key, $keyPass] : $key;
                        } else {
                            $errors[] = 'mTLS abilitato ma GOVPAY_TLS_CERT/GOVPAY_TLS_KEY non impostati';
                        }
                    }

                    $pagina = $filters['pagina'];
                    $rpp = $filters['risultatiPerPagina'];
                    $ordinamento = $filters['ordinamento'];
                    $idDominioFilter = $filters['idDominio'] !== '' ? $filters['idDominio'] : null;
                    $idA2AFilter = $filters['idA2A'] !== '' ? $filters['idA2A'] : null;
                    $idDebitore = $filters['idDebitore'] !== '' ? $filters['idDebitore'] : null;
                    $stato = $filters['stato'] !== '' ? $filters['stato'] : null;
                    $idPagamento = $filters['idPagamento'] !== '' ? $filters['idPagamento'] : null;
                    $idPendenza = $filters['idPendenza'] !== '' ? $filters['idPendenza'] : null;
                    $dataDa = $filters['dataDa'] !== '' ? $filters['dataDa'] : null;
                    $dataA = $filters['dataA'] !== '' ? $filters['dataA'] : null;
                    $direzione = $filters['direzione'] !== '' ? $filters['direzione'] : null;
                    $divisione = $filters['divisione'] !== '' ? $filters['divisione'] : null;
                    $iuv = $filters['iuv'] !== '' ? $filters['iuv'] : null;
                    $idEntrata = $filters['tipologiaPendenza'] !== '' ? $filters['tipologiaPendenza'] : null;

                    $mostraSpontanei = 'false';
                    $metadatiPaginazione = 'true';
                    $maxRisultati = 'true';

                    if ($idA2AFilter === null) {
                        $errors[] = 'Parametro idA2A obbligatorio per la ricerca pendenze';
                    } else {
                        $url = rtrim($backofficeUrl, '/') . '/pendenze';
                        $query = [
                            'pagina' => $pagina,
                            'risultatiPerPagina' => $rpp,
                            'ordinamento' => $ordinamento,
                            'campi' => null,
                            'idDominio' => $idDominioFilter,
                            'idA2A' => $idA2AFilter,
                            'idDebitore' => $idDebitore,
                            'stato' => $stato,
                            'idPagamento' => $idPagamento,
                            'idPendenza' => $idPendenza,
                            'dataDa' => $dataDa,
                            'dataA' => $dataA,
                            'direzione' => $direzione,
                            'divisione' => $divisione,
                            'iuv' => $iuv,
                            'mostraSpontaneiNonPagati' => $mostraSpontanei,
                            'metadatiPaginazione' => $metadatiPaginazione,
                            'maxRisultati' => $maxRisultati,
                            'idTipoPendenza' => $idEntrata,
                        ];

                        $query = array_filter($query, static fn($v) => $v !== null && $v !== '');

                        if (\App\Config\SettingsRepository::get('app', 'debug', 'false') === 'true') {
                            error_log('[PendenzeController] GET ' . $url . '?' . http_build_query($query));
                        }

                        $dataArr = $this->callBackofficeFindPendenze($query);

                        $extractInt = static function (array $source, array $paths): ?int {
                            foreach ($paths as $path) {
                                $cursor = $source;
                                foreach (explode('.', $path) as $segment) {
                                    if (!is_array($cursor) || !array_key_exists($segment, $cursor)) {
                                        continue 2;
                                    }
                                    $cursor = $cursor[$segment];
                                }
                                if ($cursor !== null && $cursor !== '') {
                                    return (int)$cursor;
                                }
                            }
                            return null;
                        };

                        $numPagine = $extractInt($dataArr, [
                            'numPagine',
                            'num_pagine',
                            'metaDatiPaginazione.numPagine',
                            'metaDatiPaginazione.num_pagine',
                            'metadatiPaginazione.numPagine',
                            'metadatiPaginazione.num_pagine',
                            'paginazione.numeroPagine',
                            'paginazione.numPagine',
                        ]);
                        $numRisultati = $extractInt($dataArr, [
                            'numRisultati',
                            'num_risultati',
                            'metaDatiPaginazione.numRisultati',
                            'metaDatiPaginazione.num_risultati',
                            'metadatiPaginazione.numRisultati',
                            'metadatiPaginazione.num_risultati',
                            'paginazione.numeroRisultati',
                            'paginazione.numRisultati',
                        ]);
                        if ($numPagine === null && $numRisultati !== null && $rpp > 0) {
                            $numPagine = (int)ceil($numRisultati / $rpp);
                        }
                        $results = $dataArr;

                        $basePath = $request->getUri()->getPath();
                        $qsBase = $params;
                        $qsBase['q'] = '1';
                        unset($qsBase['ordRecentiPrima'], $qsBase['highlight']);
                        $qsBase['ordinamento'] = $filters['ordinamento'];
                        $qsBase['pagina'] = $filters['pagina'];
                        $qsBase['risultatiPerPagina'] = $filters['risultatiPerPagina'];

                        $buildUrl = static fn(array $paramSet): string => $basePath . '?' . http_build_query($paramSet, '', '&', PHP_QUERY_RFC3986);
                        $extractQueryString = static function (string $link): string {
                            $parts = parse_url($link);
                            if ($parts !== false && isset($parts['query'])) {
                                return (string)$parts['query'];
                            }
                            $pos = strpos($link, '?');
                            return $pos === false ? '' : substr($link, $pos + 1);
                        };

                        if ($filters['pagina'] > 1) {
                            $prevParams = $qsBase;
                            $prevParams['pagina'] = $filters['pagina'] - 1;
                            $prevUrl = $buildUrl($prevParams);
                        }
                        if ($numPagine !== null && $filters['pagina'] < $numPagine) {
                            $nextParams = $qsBase;
                            $nextParams['pagina'] = $filters['pagina'] + 1;
                            $nextUrl = $buildUrl($nextParams);
                        }

                        $nextLinkRaw = $results['prossimiRisultati'] ?? $results['prossimi_risultati'] ?? null;
                        if ($nextUrl === null && is_string($nextLinkRaw) && $nextLinkRaw !== '') {
                            $queryString = $extractQueryString($nextLinkRaw);
                            if ($queryString !== '') {
                                $linkParams = $qsBase;
                                parse_str($queryString, $linkQuery);
                                if (isset($linkQuery['pagina'])) {
                                    $linkParams['pagina'] = max(1, (int)$linkQuery['pagina']);
                                } elseif (isset($linkQuery['page'])) {
                                    $linkParams['pagina'] = max(1, (int)$linkQuery['page']);
                                } elseif (isset($linkQuery['offset']) && isset($linkQuery['risultati_per_pagina'])) {
                                    $perPage = (int)$linkQuery['risultati_per_pagina'];
                                    $pageFromOffset = $perPage > 0 ? (int)floor(((int)$linkQuery['offset']) / $perPage) + 1 : null;
                                    if ($pageFromOffset !== null && $pageFromOffset > 0) {
                                        $linkParams['pagina'] = $pageFromOffset;
                                    }
                                }

                                if (isset($linkQuery['risultati_per_pagina'])) {
                                    $linkParams['risultatiPerPagina'] = max(1, (int)$linkQuery['risultati_per_pagina']);
                                } elseif (isset($linkQuery['risultatiPerPagina'])) {
                                    $linkParams['risultatiPerPagina'] = max(1, (int)$linkQuery['risultatiPerPagina']);
                                }

                                if (isset($linkQuery['ordinamento'])) {
                                    $linkParams['ordinamento'] = (string)$linkQuery['ordinamento'];
                                }

                                if (($linkParams['pagina'] ?? $filters['pagina']) !== $filters['pagina']) {
                                    $nextUrl = $buildUrl($linkParams);
                                }
                            }
                        }
                    }
                } catch (ClientException $ce) {
                    $errors[] = 'Errore chiamata Pendenze: ' . $ce->getMessage();
                    $detailBody = (string)$ce->getResponse()->getBody();
                    if ($detailBody !== '') {
                        $errors[] = 'Dettaglio API: ' . $detailBody;
                    }
                } catch (\Throwable $e) {
                    $errors[] = 'Errore chiamata Pendenze: ' . $e->getMessage();
                }
            }
        }

        $returnParams = null;
        $returnUrl = '/pendenze/ricerca';
        if ($filters['q'] !== null) {
            $returnParams = [
                'q' => '1',
                'pagina' => $filters['pagina'],
                'risultatiPerPagina' => $filters['risultatiPerPagina'],
                'ordinamento' => $filters['ordinamento'],
            ];
            foreach (['idDominio','idA2A','idPendenza','idDebitore','stato','idPagamento','dataDa','dataA','direzione','divisione','iuv','tipologiaPendenza'] as $key) {
                $val = $filters[$key];
                if ($val !== '') {
                    $returnParams[$key] = $val;
                }
            }
            $returnQuery = http_build_query($returnParams, '', '&', PHP_QUERY_RFC3986);
            $returnUrl = '/pendenze/ricerca' . ($returnQuery !== '' ? ('?' . $returnQuery) : '');

            $_SESSION[$sessionKey] = [
                'return_url' => $returnUrl,
                'filters' => $filters,
                'query_params' => $returnParams,
                'updated_at' => time(),
            ];
        } elseif ($sessionContext && isset($sessionContext['return_url'])) {
            $returnUrl = (string)$sessionContext['return_url'];
        }

        if ($returnUrl === '' || strpos($returnUrl, '/pendenze/ricerca') !== 0) {
            $returnUrl = '/pendenze/ricerca';
        }

        $highlightId = $params['highlight'] ?? null;
        if ($highlightId === null && isset($_SESSION['pendenze_last_highlight'])) {
            $highlightId = $_SESSION['pendenze_last_highlight'];
            unset($_SESSION['pendenze_last_highlight']);
        }

        $this->exposeCurrentUser();

        return $this->twig->render($response, 'pendenze/ricerca.html.twig', [
            'filters' => $filters,
            'errors' => $errors,
            'allowed_states' => $allowedStates,
            'results' => $results,
            'num_pagine' => $numPagine,
            'num_risultati' => $numRisultati,
            'query_made' => $queryMade,
            'prev_url' => $prevUrl,
            'next_url' => $nextUrl,
            'return_url' => $returnUrl,
            'highlight_id' => $highlightId,
            'tipologie_pendenze' => $tipologie,
        ]);
    }

    public function showInsert(Request $request, Response $response): Response
    {
        $this->exposeCurrentUser();

        // If the inserimento route is called with POST (from preview->Modifica),
        // use posted params to prefill the form via `old` variable in the template.
        $posted = (array)($request->getParsedBody() ?? []);

        // Detect BOLLOT pendenza coming back from preview "Modifica" and delegate to dedicated form
        $bolloIdTipo = SettingsRepository::get('frontoffice', 'bollo_tipo_pendenza', '') ?: 'BOLLOT';
        if (!empty($posted['idTipoPendenza']) && $posted['idTipoPendenza'] === $bolloIdTipo) {
            return $this->showNuovaBollo($request, $response);
        }

        // Recupera tipologie abilitata per il dominio (se configurato)
        $idDominio = SettingsRepository::get('entity', 'id_dominio', '');
        $tipologie = [];
        if ($idDominio) {
            try {
                $repo = new EntrateRepository();
                $tipologie = $repo->listAbilitateByDominioForUser($idDominio, (int)($_SESSION['user']['id'] ?? 0), (string)($_SESSION['user']['role'] ?? 'user'));
            } catch (\Throwable $e) {
                // Non blocchiamo la pagina: se il repository fallisce mostriamo comunque il form vuoto
                $tipologie = [];
            }
        }
        $tipologie = array_values(array_filter($tipologie, static fn($t) => empty($t['tipo_bollo'])));

        $templates = [];
        if ($idDominio && isset($_SESSION['user']['id'])) {
            try {
                $templateRepo = new \App\Database\PendenzaTemplateRepository();
                $templates = $templateRepo->findAllByDominioForUser($idDominio, (int)$_SESSION['user']['id']);
            } catch (\Throwable $e) {
                error_log("Error fetching Pendenza Templates: " . $e->getMessage());
            }
        }

        return $this->twig->render($response, 'pendenze/inserimento.html.twig', [
            'tipologie_pendenze' => $tipologie,
            'pendenza_templates' => $templates,
            'id_dominio' => $idDominio,
            'id_a2a' => SettingsRepository::get('entity', 'id_a2a', ''),
            'default_anno' => (int)date('Y'),
            'old' => $posted,
        ]);
    }

    public function showNuovaBollo(Request $request, Response $response): Response
    {
        $this->exposeCurrentUser();
        $idDominio   = SettingsRepository::get('entity', 'id_dominio', '');
        $bolloIdTipo = SettingsRepository::get('frontoffice', 'bollo_tipo_pendenza', '') ?: 'BOLLOT';
        $tipoBollo   = '01';
        $available   = false;
        if ($idDominio) {
            try {
                $det = (new EntrateRepository())->findDetails($idDominio, $bolloIdTipo);
                if ($det && !empty($det['abilitato_backoffice'])) {
                    $available = true;
                    $tipoBollo = $this->normalizeTipoBolloForBackoffice((string)($det['tipo_bollo'] ?? ''));
                }
            } catch (\Throwable $e) {}
        }
        return $this->twig->render($response, 'pendenze/nuova_bollo.html.twig', [
            'id_tipo_pendenza' => $bolloIdTipo,
            'tipo_bollo'       => $tipoBollo,
            'id_dominio'       => $idDominio,
            'disponibile'      => $available,
            'default_anno'     => (int)date('Y'),
            'old'              => (array)($request->getParsedBody() ?? []),
        ]);
    }

    public function showBulkInsert(Request $request, Response $response): Response
    {
        $this->exposeCurrentUser();
        return $this->twig->render($response, 'pendenze/inserimento_massivo.html.twig');
    }

    /**
     * Anteprima della pendenza prima dell'invio: rende una pagina di conferma
     */
    public function preview(Request $request, Response $response): Response
    {
        $this->exposeCurrentUser();
        $params = (array)($request->getParsedBody() ?? []);
        // Validazioni leggere: ricava campi essenziali e passa alla view di conferma
        $errors = [];
        $idTipo = trim((string)($params['idTipoPendenza'] ?? ''));
        $causale = trim((string)($params['causale'] ?? ''));
        $importo = $params['importo'] ?? '';
        $voci = $params['voci'] ?? [];

        // BOLLOT: generate causale/importo server-side from voci (JS may not have run)
        $bolloIdTipo = SettingsRepository::get('frontoffice', 'bollo_tipo_pendenza', '') ?: 'BOLLOT';
        $isBollo = ($idTipo !== '' && $idTipo === $bolloIdTipo);
        if ($isBollo) {
            $vociValidi = array_values(array_filter(is_array($voci) ? $voci : [], static fn($v) => trim((string)($v['descrizione'] ?? '')) !== ''));
            $voceCount = max(1, count($vociValidi));
            if ($causale === '') {
                $anno = trim((string)($params['annoRiferimento'] ?? date('Y')));
                $causale = 'Marca da bollo - Anno ' . $anno . ' - N.' . $voceCount . ' document' . ($voceCount === 1 ? 'o' : 'i');
                $params['causale'] = $causale;
            }
            $importoNum = (float)str_replace(',', '.', (string)$importo);
            if ($importo === '' || !is_numeric(str_replace(',', '.', (string)$importo)) || $importoNum <= 0) {
                $importo = number_format($voceCount * 16.0, 2, '.', '');
                $params['importo'] = $importo;
            }
        }

        if ($idTipo === '') $errors[] = 'Tipologia pendenza obbligatoria';
        if ($causale === '') $errors[] = 'Causale obbligatoria';
        if ($importo === '' || !is_numeric(str_replace(',', '.', (string)$importo))) $errors[] = 'Importo non valido';
        // Normalizza importo
        $importoFloat = is_numeric(str_replace(',', '.', (string)$importo)) ? (float)str_replace(',', '.', (string)$importo) : 0.0;

        // Recupera tipologia per mostrare descrizione
        $idDominio = SettingsRepository::get('entity', 'id_dominio', '');
        $tipologia = null;
        if ($idDominio && $idTipo) {
            try {
                $repo = new EntrateRepository();
                $tipologia = $repo->findDetails($idDominio, $idTipo);
            } catch (\Throwable $_) { $tipologia = null; }
        }

        // Calcola i canali di notifica attesi (non bloccante)
        $canaliNotifica = [];
        $sog = $params['soggettoPagatore'] ?? [];
        if (!is_array($sog)) $sog = [];
        $tipoSogPreview = strtoupper((string)($sog['tipo'] ?? 'F'));
        $emailPreview = trim((string)($sog['email'] ?? ''));
        $cfPreview = strtoupper(trim((string)($sog['identificativo'] ?? '')));

        if ($emailPreview !== '' && filter_var($emailPreview, FILTER_VALIDATE_EMAIL)) {
            $canaliNotifica[] = ['canale' => 'email', 'label' => 'Email', 'attivo' => true, 'motivo' => null];
        } else {
            $canaliNotifica[] = ['canale' => 'email', 'label' => 'Email', 'attivo' => false, 'motivo' => 'Indirizzo email non fornito o non valido'];
        }

        if ($tipoSogPreview === 'F' && $cfPreview !== '') {
            // Verifica se esiste un servizio IO per questa tipologia o il default
            $ioAttivo = false;
            $ioMotivo = null;
            try {
                $ioRepo = new \App\Database\IoServiceRepository();
                $ioSvc = $ioRepo->getTipologiaService($idTipo) ?? $ioRepo->findDefault();
                if ($ioSvc !== null) {
                    $ioAttivo = true;
                } else {
                    $ioMotivo = 'Nessun servizio App IO configurato (né per tipologia né predefinito)';
                }
            } catch (\Throwable $_) {
                $ioMotivo = 'Impossibile verificare la configurazione App IO';
            }
            $canaliNotifica[] = ['canale' => 'app_io', 'label' => 'App IO', 'attivo' => $ioAttivo, 'motivo' => $ioMotivo];
        } else {
            $canaliNotifica[] = [
                'canale' => 'app_io',
                'label' => 'App IO',
                'attivo' => false,
                'motivo' => $tipoSogPreview !== 'F'
                    ? 'App IO disponibile solo per soggetti Persona Fisica (F)'
                    : 'Codice fiscale non fornito',
            ];
        }

        $template = $isBollo ? 'pendenze/conferma_bollo.html.twig' : 'pendenze/conferma.html.twig';
        return $this->twig->render($response, $template, [
            'errors' => $errors,
            'params' => $params,
            'tipologia' => $tipologia,
            'importo' => $importoFloat,
            'voci' => $voci,
            'canali_notifica' => $canaliNotifica,
        ]);
    }

    /**
     * Mostra la form per generare le rate di una pendenza (da preview)
     */
    public function showRateizzazione(Request $request, Response $response): Response
    {
        $this->exposeCurrentUser();
        $params = (array)($request->getParsedBody() ?? []);
        // Attendi i dati della pendenza da preview
        $importo = is_numeric(str_replace(',', '.', (string)($params['importo'] ?? ''))) ? (float)str_replace(',', '.', (string)$params['importo']) : 0.0;
        $defaultRates = (int)($params['rate'] ?? 3);
        $rate = max(1, $defaultRates);
        // If the caller provided explicit parts (from preview/previous edit), prefer them
        // and preserve any empty dataScadenza values the user left blank. Only when no
        // parts are provided we generate defaults via the service.
        $parts = [];
        if (!empty($params['parts']) && is_array($params['parts'])) {
            foreach ($params['parts'] as $k => $pp) {
                $idx = is_numeric($k) ? ((int)$k) : $k;
                $parts[] = [
                    'indice' => isset($pp['indice']) ? (int)$pp['indice'] : ($idx + 1),
                    'importo' => isset($pp['importo']) ? $pp['importo'] : (isset($pp['amount']) ? $pp['amount'] : ''),
                    // preserve submitted names and empty strings (do not fill defaults)
                    'dataValidita' => $pp['dataValidita'] ?? $pp['data_validita'] ?? '',
                    'dataScadenza' => array_key_exists('dataScadenza', $pp) ? ($pp['dataScadenza'] ?? '') : ($pp['data_scadenza'] ?? ''),
                ];
            }
        } else {
            // Build default parts using service
            $parts = \App\Services\RateizzazioneService::buildPartsWithDates($importo, $rate);
        }
        return $this->twig->render($response, 'pendenze/rateizzazione.html.twig', [
            'params' => $params,
            'importo' => $importo,
            'parts' => $parts,
        ]);
    }

    /**
     * Riceve la richiesta di creare la pendenza con le rate specificate.
     * Valida la somma e poi richiama internamente create() con i parametri modificati
     */
    public function createRateizzazione(Request $request, Response $response): Response
    {
        $this->exposeCurrentUser();
        $params = (array)($request->getParsedBody() ?? []);
        // Safety guard: require an explicit confirmation flag to actually create the rates.
        // This avoids accidental creation when a POST targeting this route is triggered
        // by navigation or ambiguous submissions (e.g. from the rateizzazione 'Annulla').
        if (empty($params['confirm_create_rate'])) {
            // Delegate back to preview to show the confirmation page instead of creating.
            return $this->preview($request, $response);
        }
        $originalJson = $params['original_params'] ?? null;
        $orig = $originalJson ? json_decode($originalJson, true) : [];
        // Merge explicit posted scalar values over decoded original (safety)
        foreach ($params as $k => $v) {
            // Evitiamo di propagare parametri della view (es. 'return') nei
            // payload inviati al Backoffice. Skip espliciti per i parametri
            // usati solo dalla UI.
            if (in_array($k, ['original_params', 'parts', 'return', 'submit', 'csrf_token'], true)) continue;
            if (is_array($v)) continue; // parts or nested arrays handled elsewhere
            $orig[$k] = $v;
        }
        // Flag rata unica solo dal POST corrente (original_params puo' essere stantio):
        // vale anche per i re-render d'errore, che usano $orig.
        $orig = \App\Services\RateizzazioneSceltaService::conFlagDalPost(is_array($orig) ? $orig : [], $params);
        $parts = $params['parts'] ?? [];
        // Normalizza importi
        $sumCents = 0;
        foreach ($parts as $p) {
            $raw = (string)($p['importo'] ?? '');
            $v = is_numeric(str_replace(',', '.', $raw)) ? (float)str_replace(',', '.', $raw) : 0.0;
            $sumCents += (int)round($v * 100);
        }
        $originalTotalRaw = (string)($orig['importo'] ?? '');
        $originalTotal = is_numeric(str_replace(',', '.', $originalTotalRaw)) ? (float)str_replace(',', '.', $originalTotalRaw) : 0.0;
        $totalCents = (int)round($originalTotal * 100);
        if ($sumCents !== $totalCents) {
            // Ritorna al form di rateizzazione con messaggio d'errore e dati ricostruiti
            $error = 'La somma delle rate (' . number_format($sumCents/100, 2, ',', '.') . ') non corrisponde esattamente all\'importo totale (' . number_format($totalCents/100, 2, ',', '.') . ').';
            return $this->twig->render($response, 'pendenze/rateizzazione.html.twig', [
                'params' => $orig,
                'importo' => $totalCents/100,
                'parts' => $parts,
                'errors' => [$error],
            ]);
        }
        // Costruisci il documento di rateizzazione e non sostituire le voci originali.
        // Manteniamo le voci originali (la pendenza rimane concettualmente la stessa)
        $doc = is_array($orig['documento'] ?? null) ? $orig['documento'] : [];
        // assicurati identificativo/descrizione documento
        if (empty($doc['identificativo'])) {
            try {
                $doc['identificativo'] = 'RATA-' . substr(bin2hex(random_bytes(6)), 0, 12);
            } catch (\Throwable $_) {
                $doc['identificativo'] = 'RATA-' . uniqid();
            }
        }
        // Imposta la descrizione del documento sulla causale originale (dal form precedente),
        // aggiungendo il numero di rate tra parentesi.
        $originalCausale = $orig['causale'] ?? 'Pagamento rateizzato';
        $numRate = count($parts);
        $doc['descrizione'] = trim((string)$originalCausale) . " ({$numRate} rate)";

        $doc['rata'] = [];
        foreach ($parts as $idx => $p) {
            $doc['rata'][] = [
                'indice' => isset($p['indice']) ? (int)$p['indice'] : ($idx + 1),
                'importo' => is_numeric(str_replace(',', '.', (string)($p['importo'] ?? ''))) ? (float)str_replace(',', '.', (string)$p['importo']) : 0.0,
                'dataValidita' => $p['dataValidita'] ?? ($p['data_validita'] ?? null),
                'dataScadenza' => $p['dataScadenza'] ?? ($p['data_scadenza'] ?? null),
            ];
        }

        // Merge: mantieni le voci originali e aggiungi il documento + metadata di rate
        $merged = $orig;
        $merged['documento'] = $doc;
        $merged['proprieta'] = is_array($merged['proprieta'] ?? null) ? $merged['proprieta'] : [];
        
        // Inject operator and source information
        $merged['datiAllegati'] = $merged['datiAllegati'] ?? [];
        $merged['datiAllegati']['operatore'] = $this->getCurrentOperatorString();
        $merged['datiAllegati']['sorgente'] = 'GIL-Backoffice';

        $merged['proprieta']['numeroRate'] = count($parts);
        $merged['proprieta']['rate'] = $doc['rata'];

        // Genera un idPendenza deterministico (client-side) se non fornito, in modo
        // che il redirect al dettaglio sia prevedibile. Rispetta il pattern
        // (^ [A-Za-z0-9\-_]{1,35} $)
        $idPendenzaRaw = trim((string)($merged['idPendenza'] ?? ''));
        if ($idPendenzaRaw === '') {
            try {
                $rand = bin2hex(random_bytes(8));
            } catch (\Throwable $_) {
                $rand = preg_replace('/[^A-Za-z0-9]/', '', uniqid());
            }
            $idPendenzaCand = 'GIL-' . substr($rand, 0, 16);
        } else {
            $idPendenzaCand = $idPendenzaRaw;
        }
        $idPendenzaSanitized = preg_replace('/[^A-Za-z0-9\-_]/', '-', $idPendenzaCand);
        $idPendenzaSanitized = substr($idPendenzaSanitized, 0, 35);
        $merged['idPendenza'] = $idPendenzaSanitized;

    // Inviare ogni rata come singola pendenza attraverso l'API Pendenze (PUT).
    // Creiamo una pendenza per ogni rata e chiamiamo internamente
    // sendPendenzaToBackoffice(). Se tutte le invii hanno successo, redirect
    // alla ricerca; altrimenti mostriamo gli errori.
    $created = [];
    $responses = [];
    $allErrors = [];
    $baseId = $merged['idPendenza'];
    $totalParts = count($parts); // Numero totale delle rate
    $rateIdTipo = trim((string)($merged['idTipoPendenza'] ?? ($orig['idTipoPendenza'] ?? '')));
    if ($rateIdTipo === '') {
        return $this->twig->render($response, 'pendenze/rateizzazione.html.twig', [
            'params' => $orig,
            'importo' => $originalTotal,
            'parts' => $parts,
            'errors' => ['Tipologia pendenza mancante: impossibile creare le rate.'],
        ]);
    }

    // ── Rata unica a scelta (<base>-RU) ─────────────────────────────────────
    // Flag in $orig gia' normalizzati dal POST corrente (conFlagDalPost).
    $ruResult = null;
    if (!empty($orig['crea_rata_unica'])) {
        $idRate = [];
        foreach ($parts as $idx => $p) {
            $idRate[] = $baseId . '-R' . (isset($p['indice']) ? (int)$p['indice'] : ($idx + 1));
        }
        $idRu = \App\Services\RateizzazioneSceltaService::idRataUnica((string)$baseId);
        $merged['datiAllegati'][\App\Services\RateizzazioneSceltaService::MARKER_KEY] =
            \App\Services\RateizzazioneSceltaService::buildMarker($idRu, $idRate);

        $ruErrors = [];
        $ruPayload = $this->buildRataUnicaPayload($merged, $orig, $parts, $rateIdTipo, $originalTotal, (string)($orig['rata_unica_scadenza'] ?? ''), $ruErrors);
        if (empty($ruErrors)) {
            $ruRes = $this->sendPendenzaToBackoffice($this->preparaPayloadRata($ruPayload), $idRu);
            if (!empty($ruRes['success'])) {
                $ruResult = [
                    'idPendenza'   => $ruRes['idPendenza'] ?? $idRu,
                    'importo'      => $originalTotal,
                    'dataValidita' => $ruPayload['dataValidita'] ?? null,
                    'dataScadenza' => $ruPayload['dataScadenza'] ?? null,
                    'numeroAvviso' => self::estraiNumeroAvviso($ruRes['response'] ?? null),
                ];
            } else {
                $ruErrors = (array)($ruRes['errors'] ?? ['Errore invio pendenza']);
            }
        }
        if (!empty($ruErrors)) {
            // Piano "a scelta" mai parziale: nessuna rata se la rata unica non e' creata.
            return $this->twig->render($response, 'pendenze/rateizzazione.html.twig', [
                'params' => $orig,
                'importo' => $originalTotal,
                'parts' => $parts,
                'errors' => array_map(static fn($e): string => 'Rata unica: ' . (string)$e, $ruErrors),
            ]);
        }
    }

    foreach ($parts as $idx => $p) {
        $rIndex = isset($p['indice']) ? (int)$p['indice'] : ($idx + 1);
        $single = $merged;
        // Ogni rata deve riportare esplicitamente la tipologia.
        $single['idTipoPendenza'] = $rateIdTipo;
        // imposta importo e date specifiche della rata
        $single['importo'] = is_numeric(str_replace(',', '.', (string)($p['importo'] ?? ''))) ? (float)str_replace(',', '.', (string)$p['importo']) : 0.0;
        if (!empty($p['dataValidita'])) $single['dataValidita'] = $p['dataValidita'];
        if (!empty($p['dataScadenza'])) $single['dataScadenza'] = $p['dataScadenza'];
        $docSingle = $single['documento'];
        $docSingle['rata'] = $rIndex;

        // *** INIZIO MODIFICA DESCRIZIONE SINGOLA RATA ***
        // Recupera la causale originale (che è la "Descrizione originale" dal form)
        $originalCausale = $orig['causale'] ?? 'Pagamento rateizzato';
        // Assicurati che rIndex sia un intero valido
        if (!is_int($rIndex) || $rIndex < 1) {
            $rIndex = $idx + 1;
        }
        // Assicurati che totalParts sia un intero valido
        if ($totalParts < 1) {
            $totalParts = count($parts);
        }
        // Imposta la causale della singola rata
        $single['causale'] = trim((string)$originalCausale) . " (Rata {$rIndex} di {$totalParts})";
        // Imposta anche la descrizione del documento della singola rata (per completezza)
        $docSingle['descrizione'] = trim((string)$originalCausale) . " (Rate {$totalParts})";
        // *** FINE MODIFICA DESCRIZIONE SINGOLA RATA ***

        $single['documento'] = $docSingle;
        // idPendenza per la rata
        $idPForRate = ($baseId !== '' ? $baseId : (function() {
            try { return 'GIL-' . substr(bin2hex(random_bytes(8)), 0, 16); } catch (\Throwable $_) { return 'GIL-' . uniqid(); }
        })()) . '-R' . $rIndex;
        $single['idPendenza'] = preg_replace('/[^A-Za-z0-9\-_]/', '-', substr((string)$idPForRate, 0, 35));

        // DB-first: normalize voci (try to enrich from DB and validate required accounting fields)
        $localVociErrors = [];
        $idDominioUsed = $single['idDominio'] ?? (SettingsRepository::get('entity', 'id_dominio', ''));
        // Preserve the original voci as basis for proportional allocation
        $originalVociBasis = is_array($single['voci'] ?? null) ? $single['voci'] : [];
        $single['voci'] = $this->buildVociForInsertionFromMerged($single, $single['voci'] ?? [], $idDominioUsed, $localVociErrors);

        // Ensure the sum of voce.importo equals the rata importo by allocating
        // amounts proportionally (in cents) based on the original voci basis.
        $rateTotal = is_numeric(str_replace(',', '.', (string)$single['importo'])) ? (float)str_replace(',', '.', (string)$single['importo']) : 0.0;
        $rateCents = (int)round($rateTotal * 100);
        $allocatedCents = [];
        $numBuilt = count($single['voci']);
        $origSum = 0.0;
        foreach ($originalVociBasis as $ov) {
            $origSum += is_numeric(str_replace(',', '.', (string)($ov['importo'] ?? 0))) ? (float)str_replace(',', '.', (string)$ov['importo']) : 0.0;
        }
        // Choose an allocation basis: original basis if counts match and sum > 0,
        // otherwise fall back to built voci amounts; if still zero, equal split.
        $basis = $originalVociBasis;
        $basisSum = $origSum;
        if ($basisSum <= 0.0 || count($basis) !== $numBuilt) {
            $basis = $single['voci'];
            $basisSum = 0.0;
            foreach ($basis as $b) {
                $basisSum += is_numeric(str_replace(',', '.', (string)($b['importo'] ?? 0))) ? (float)str_replace(',', '.', (string)$b['importo']) : 0.0;
            }
        }

        if ($numBuilt === 0) {
            $localVociErrors[] = 'Nessuna voce definita per la rata.';
        } else {
            if ($basisSum > 0.0) {
                // proportional allocation
                for ($i = 0; $i < $numBuilt; $i++) {
                    $share = is_numeric(str_replace(',', '.', (string)($basis[$i]['importo'] ?? 0))) ? (float)str_replace(',', '.', (string)$basis[$i]['importo']) : 0.0;
                    $allocatedCents[$i] = (int)round(($share / $basisSum) * $rateCents);
                }
            } else {
                // equal split
                $base = intdiv($rateCents, $numBuilt);
                $rem = $rateCents - ($base * $numBuilt);
                for ($i = 0; $i < $numBuilt; $i++) {
                    $allocatedCents[$i] = $base + ($i < $rem ? 1 : 0);
                }
            }

            // Fix rounding differences by distributing the diff across entries
            $sumAllocated = array_sum($allocatedCents);
            $diff = $rateCents - $sumAllocated;
            if ($diff !== 0) {
                $step = $diff > 0 ? 1 : -1;
                $remain = abs($diff);
                for ($k = 0; $k < $remain; $k++) {
                    $idx = $k % $numBuilt;
                    $allocatedCents[$idx] += $step;
                }
            }

            // Apply allocated amounts back to built voci
            for ($i = 0; $i < $numBuilt; $i++) {
                $single['voci'][$i]['importo'] = ($allocatedCents[$i] ?? 0) / 100.0;

                // *** INIZIO MODIFICA RICHIESTA ***
                // Modifica la descrizione della voce per includere il numero rata
                $originalDesc = $single['voci'][$i]['descrizione'] ?? $merged['causale'] ?? 'Pagamento';
                // Rimuovi eventuale "Rata X di Y" precedente se la descrizione la conteneva già
                $originalDesc = preg_replace('/\s*\(Rata \d+ di \d+\)$/', '', $originalDesc);
                $single['voci'][$i]['descrizione'] = trim($originalDesc) . " (Rata {$rIndex} di {$totalParts})";
                // *** FINE MODIFICA RICHIESTA ***
            }

            if (\App\Config\SettingsRepository::get('app', 'debug', 'false') === 'true') {
                Logger::getInstance()->debug('Allocated voce importi per rata', [
                    'idPendenza' => $idPForRate,
                    'rata_importo' => $rateTotal,
                    'basis_sum' => $basisSum,
                    'allocated' => array_map(fn($c) => $c / 100.0, $allocatedCents),
                ]);
            }
        }
        if (!empty($localVociErrors)) {
            foreach ($localVociErrors as $le) $allErrors[] = "Rata {$rIndex}: " . $le;
            // skip sending this rata
            continue;
        }

        $single = $this->preparaPayloadRata($single);

        // idPendenza solo nell'URL
        $idForUrl = $idPForRate;

        // Invia singola pendenza
        $res = $this->sendPendenzaToBackoffice($single, $idForUrl);
        $responses[] = $res;
        if (!empty($res) && !empty($res['success'])) {
            $created[] = $res['idPendenza'] ?? $idForUrl;
        } else {
            $errs = $res['errors'] ?? ['Errore invio pendenza rata ' . $rIndex];
            foreach ((array)$errs as $e) $allErrors[] = "Rata {$rIndex}: " . (string)$e;
        }
    }

    // moved buildVociForInsertionFromMerged to class scope (below)

    if (empty($allErrors)) {
        // Tutte le rate inviate con successo: costruiamo un documento multirata
        // da poter stampare. Salviamo in sessione il documento sintetico con le
        // risposte per ogni rata (ad uso stampa/preview).
        $multi = [
            'documento' => $merged['documento'],
            'proprieta' => $merged['proprieta'],
            'soggettoPagatore' => $merged['soggettoPagatore'] ?? null,
            'voci' => $merged['voci'] ?? null,
            'idDominio' => $merged['idDominio'] ?? (SettingsRepository::get('entity', 'id_dominio', '')),
            'rates' => [],
            'responses' => $responses,
            'rataUnica' => $ruResult,
        ];
        foreach ($parts as $i => $p) {
            $rateId = $created[$i] ?? null;
            $rateResp = $controllerRate = null; // placeholder
            // sendPendenzaToBackoffice returns 'response' when available; try to get it
            // from past call results: in our loop above we used $res variable but
            // did not persist it — modify loop to persist responses if needed.
        }
        // Forniamo un semplice array con gli id creati e i metadati della rata
        foreach ($created as $i => $cid) {
            $r = $parts[$i] ?? [];
            $resp = $responses[$i]['response'] ?? null;
            $numeroAvviso = self::estraiNumeroAvviso($resp);
            $multi['rates'][] = [
                'idPendenza' => $cid,
                'indice' => $r['indice'] ?? ($i + 1),
                'importo' => $r['importo'] ?? null,
                'dataValidita' => $r['dataValidita'] ?? null,
                'dataScadenza' => $r['dataScadenza'] ?? null,
                'numeroAvviso' => $numeroAvviso,
                'backoffice_response' => $resp,
            ];
        }
        // Memorizza il documento sintetico in sessione per il rendering/stampa
        if (session_status() !== PHP_SESSION_ACTIVE) @session_start();
        $_SESSION['multi_rate_document'] = $multi;

        // ── Notifiche rateizzazione ───────────────────────────────────────────
        $payerForNotify       = $merged['soggettoPagatore'] ?? [];
        $payerEmail           = trim((string)($payerForNotify['email'] ?? ''));
        $payerAnagrafica      = trim((string)($payerForNotify['anagrafica'] ?? ''));
        $payerCf              = trim((string)($payerForNotify['identificativo'] ?? ''));
        $payerTipo            = strtoupper((string)($payerForNotify['tipo'] ?? 'F'));
        $originalCausaleForNotify = trim((string)($orig['causale'] ?? 'Pagamento rateizzato'));
        $idTipoPendenzaNotify = (string)($orig['idTipoPendenza'] ?? '');
        $notifyAppName        = (string)(SettingsRepository::get('entity', 'name', 'GIL'));
        $frontofficeUrl       = $this->resolveFrontofficePublicBaseUrl($request);
        $idDominioNotify      = $merged['idDominio'] ?? (SettingsRepository::get('entity', 'id_dominio', ''));
        // Al cittadino la descrizione della tipologia, non il codice tassonomia.
        $tipologiaNotify      = \App\Services\TipologiaLabel::of($idTipoPendenzaNotify, (string)$idDominioNotify);
        $numeroDocumento      = (string)($multi['documento']['identificativo'] ?? '');
        $multiratePdfUrl      = ($frontofficeUrl !== '' && $numeroDocumento !== '')
            ? $this->buildMultiratePdfUrl($frontofficeUrl, $numeroDocumento)
            : '';

        // 1. Email: un'unica email di riepilogo del piano rateale
        if ($payerEmail !== '' && filter_var($payerEmail, FILTER_VALIDATE_EMAIL)) {
            try {
                $mailer      = \App\Services\MailerService::forSuite('backoffice');
                $ratesForEmail = [];
                foreach ($multi['rates'] as $rate) {
                    $rAvviso  = (string)($rate['numeroAvviso'] ?? '');
                    $ratePdf  = ($frontofficeUrl !== '' && $rAvviso !== '')
                        ? $this->buildPdfDownloadUrl($frontofficeUrl, $idDominioNotify, $payerCf, '', $rAvviso)
                        : '';
                    $ratePay  = ($frontofficeUrl !== '' && $rAvviso !== '')
                        ? $this->buildCheckoutStartUrl($frontofficeUrl, $payerCf, '', $rAvviso)
                        : '';
                    $ratesForEmail[] = [
                        'indice'       => $rate['indice'],
                        'importo'      => $rate['importo'] ?? null,
                        'dataScadenza' => $rate['dataScadenza'] ?? null,
                        'dataValidita' => $rate['dataValidita'] ?? null,
                        'numeroAvviso' => $rAvviso !== '' ? $rAvviso : null,
                        'pdfUrl'       => $ratePdf,
                        'paymentUrl'   => $ratePay,
                    ];
                }
                $emailData = [
                    'causale'         => $originalCausaleForNotify,
                    'tipologia'       => $tipologiaNotify,
                    'importo_totale'  => $originalTotal,
                    'multiratePdfUrl' => $multiratePdfUrl,
                    'rates'           => $ratesForEmail,
                ];
                if ($ruResult !== null) {
                    $ruAvviso = (string)($ruResult['numeroAvviso'] ?? '');
                    $emailData['rataUnica'] = [
                        'importo'      => $ruResult['importo'],
                        'dataScadenza' => $ruResult['dataScadenza'],
                        'dataValidita' => $ruResult['dataValidita'],
                        'numeroAvviso' => $ruAvviso !== '' ? $ruAvviso : null,
                        'pdfUrl'       => ($frontofficeUrl !== '' && $ruAvviso !== '')
                            ? $this->buildPdfDownloadUrl($frontofficeUrl, $idDominioNotify, $payerCf, '', $ruAvviso) : '',
                        'paymentUrl'   => ($frontofficeUrl !== '' && $ruAvviso !== '')
                            ? $this->buildCheckoutStartUrl($frontofficeUrl, $payerCf, '', $ruAvviso) : '',
                    ];
                }
                $notifResult = $mailer->sendRateizzazioneNotification(
                    $payerEmail,
                    $payerAnagrafica,
                    $emailData,
                    $notifyAppName,
                    $this->resolveEmbeddedLogoPath()
                );
                if ($notifResult['esito'] === 'OK') {
                    if (!empty($created)) {
                        $this->addNotificationToPendenza((string)$created[0], $notifResult, 'Notifica email rateizzazione');
                    }
                    $_SESSION['flash'][] = ['type' => 'info', 'text' => 'Email di riepilogo rateizzazione inviata al cittadino'];
                } else {
                    $_SESSION['flash'][] = ['type' => 'warning', 'text' => 'Email non inviata: ' . ($notifResult['errore'] ?? 'errore sconosciuto')];
                }
            } catch (\Throwable $e) {
                Logger::getInstance()->error('Eccezione email notifica rateizzazione', ['exception' => $e->getMessage()]);
                $_SESSION['flash'][] = ['type' => 'warning', 'text' => 'Impossibile inviare email di notifica rateizzazione'];
            }
        }

        // 2. App IO: una notifica per ogni rata individuale
        if (!empty($created) && $payerTipo === 'F' && $payerCf !== '') {
            try {
                $ioRepo    = new \App\Database\IoServiceRepository();
                $idTipo    = $orig['idTipoPendenza'] ?? null;
                $ioService = $ioRepo->getTipologiaService($idTipo) ?? $ioRepo->findDefault();

                if ($ioService) {
                    $ioSvc    = new \App\Services\AppIoService();
                    $numRates = count($multi['rates']);
                    $ioErrors       = 0;
                    // Rateizzazione a scelta: un messaggio in piu' per la rata unica (N+1)
                    $ioItems = $multi['rates'];
                    if ($ruResult !== null) {
                        array_unshift($ioItems, $ruResult + ['unica' => true]);
                    }
                    $numIo = count($ioItems);

                    foreach ($ioItems as $i => $rate) {
                        $isUnica     = !empty($rate['unica']);
                        $rIdx        = $rate['indice'] ?? ($i + 1);
                        $suffisso    = $isUnica ? ' (Rata unica)' : " (Rata {$rIdx} di {$numRates})";
                        $rateImporto = is_numeric(str_replace(',', '.', (string)($rate['importo'] ?? 0)))
                                       ? (float)str_replace(',', '.', (string)$rate['importo']) : 0.0;
                        $rateScadenza = $rate['dataScadenza'] ?? null;
                        $rateAvviso   = $rate['numeroAvviso'] ?? null;
                        $rateId       = (string)($rate['idPendenza'] ?? '');

                        $ioSubject = substr(
                            'Pendenza PagoPA - ' . $originalCausaleForNotify . $suffisso,
                            0, 120
                        );
                        $rateDataValidita = $rate['dataValidita'] ?? null;

                        $markdown  = "## Pendenza PagoPA\n\n";
                        $markdown .= "**Causale**: {$originalCausaleForNotify}{$suffisso}\n\n";
                        if ($ruResult !== null) {
                            $markdown .= $isUnica
                                ? "Puoi pagare in unica soluzione oppure a rate: pagata un'opzione, l'altra verrà annullata.\n\n"
                                : "In alternativa puoi pagare in unica soluzione: pagata un'opzione, l'altra verrà annullata.\n\n";
                        }
                        if ($tipologiaNotify !== '') {
                            $markdown .= "**Tipologia**: {$tipologiaNotify}\n\n";
                        }
                        $markdown .= "**Importo**: € " . number_format($rateImporto, 2, ',', '.') . "\n\n";
                        if ($rateAvviso !== null && $rateAvviso !== '') {
                            $markdown .= "**Numero avviso**: {$rateAvviso}\n\n";
                        }
                        // Scadenza con fallback su dataValidita (fix 2/6)
                        $effectiveScadenza = (($rateScadenza !== null && $rateScadenza !== '') ? $rateScadenza : $rateDataValidita);
                        if ($effectiveScadenza !== null && $effectiveScadenza !== '') {
                            $markdown .= "**Scadenza**: {$effectiveScadenza}\n\n";
                        }
                        if ($frontofficeUrl !== '' && $rateAvviso !== null && $rateAvviso !== '') {
                            $ratePdfUrl = $this->buildPdfDownloadUrl($frontofficeUrl, $idDominioNotify, $payerCf, '', $rateAvviso);
                            if ($ratePdfUrl !== '') {
                                $markdown .= "[Scarica il PDF dell'avviso]({$ratePdfUrl})\n\n";
                            }
                            // Rimosso link "Paga ora" testuale: il tasto ufficiale è nel paymentData (fix 5)
                        }

                        $dueDate     = null;
                        $paymentData = null;
                        // dataValidita come fallback per dueDate (fix 6)
                        if ($effectiveScadenza !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $effectiveScadenza)) {
                            $dueDate = $effectiveScadenza . 'T00:00:00Z';
                        }
                        if ($rateAvviso !== null && $rateAvviso !== '') {
                            $paymentData = [
                                'noticeNumber'        => $rateAvviso,
                                'amount'              => (int)round($rateImporto * 100),
                                'invalidAfterDueDate' => false,
                            ];
                        }

                        $ioResult = $ioSvc->sendMessage(
                            (string)$ioService['api_key_primaria'],
                            $payerCf,
                            $ioSubject,
                            $markdown,
                            $dueDate,
                            $paymentData
                        );

                        if (($ioResult['esito'] ?? 'KO') === 'OK' && $rateId !== '') {
                            $ioNotification = [
                                'timestamp'    => date('Y-m-d H:i:s'),
                                'esito'        => 'OK',
                                'canale'       => 'app_io',
                                'destinatario' => $ioResult['id'] ?? 'N/A',
                                'message_id'   => $ioResult['id'] ?? null,
                            ];
                            $this->addNotificationToPendenza($rateId, $ioNotification, ($isUnica ? "Notifica App IO rata unica" : "Notifica App IO rata {$rIdx}"));
                        } else {
                            $ioErrors++;
                            Logger::getInstance()->warning('Errore notifica App IO rata rateizzazione', [
                                'idPendenza' => $rateId,
                                'rata'       => $rIdx,
                                'errore'     => $ioResult['errore'] ?? 'sconosciuto',
                            ]);
                        }
                    }

                    $sent = $numIo - $ioErrors;
                    if ($sent > 0) {
                        $_SESSION['flash'][] = ['type' => 'info', 'text' => "Notifiche App IO inviate per {$sent} di {$numIo} avvisi"];
                    }
                    if ($ioErrors > 0) {
                        $_SESSION['flash'][] = ['type' => 'warning', 'text' => "{$ioErrors} notifiche App IO non inviate"];
                    }
                }
            } catch (\Throwable $e) {
                Logger::getInstance()->error('Eccezione notifiche App IO rateizzazione', ['exception' => $e->getMessage()]);
                $_SESSION['flash'][] = ['type' => 'warning', 'text' => 'Impossibile inviare notifiche App IO per le rate'];
            }
        }
        // ─────────────────────────────────────────────────────────────────────

        if ($ruResult !== null) {
            $_SESSION['flash'][] = ['type' => 'success', 'text' => 'Rata unica creata: ' . $ruResult['idPendenza']];
        }
        if (!empty($created)) {
            foreach ($created as $c) {
                $_SESSION['flash'][] = ['type' => 'success', 'text' => 'Pendenza creata: ' . $c];
            }
            // Redirect to the dettaglio of the first created rata (behaviour like insertion)
            $firstId = $created[0];
            $loc = '/pendenze/dettaglio/' . rawurlencode((string)$firstId) . '?from=insert';
            return $response->withHeader('Location', $loc)->withStatus(302);
        } else {
            $_SESSION['flash'][] = ['type' => 'success', 'text' => 'Rate create con successo'];
            // Fallback: preview multi-rate document
            $loc = '/pendenze/multirata/preview';
            return $response->withHeader('Location', $loc)->withStatus(302);
        }
    }

    // Se siamo qui, almeno una rata ha fallito: ritorniamo al form con errori
    if ($ruResult !== null) {
        $allErrors[] = 'Attenzione: la rata unica ' . $ruResult['idPendenza']
            . ' e le rate senza errori sono state create comunque: verificarle prima di riprovare.';
    }
    return $this->twig->render($response, 'pendenze/rateizzazione.html.twig', [
        'params' => $orig,
        'importo' => $originalTotal,
        'parts' => $parts,
        'errors' => $allErrors,
    ]);
    }

    /**
     * Helper: invia singola pendenza al backoffice. Ritorna array con chiavi
     * 'success' (bool), 'idPendenza' e 'errors' (array)
     */
    public function sendPendenzaToBackoffice(array $payload, ?string $idPendenza = null): array
    {
        $ctx = $this->createRequestContext();
        if (isset($ctx['errors'])) {
            return ['success' => false, 'errors' => $ctx['errors']];
        }
        [$backofficeUrl, $idA2A, $guzzleOptions] = [$ctx['backofficeUrl'], $ctx['idA2A'], $ctx['guzzleOptions']];
        $errors = [];
        $warnings = [];

        $idP = '';
        try {
            // GovPayClientFactory: TLS 1.2, Connection: close, retry di rete. Il retry di rete
            // e' sicuro anche sulla PUT: PUT /pendenze/{idA2A}/{idPendenza} e' idempotente
            // sull'idPendenza (spec GovPay addPendenza: id gia' presente -> aggiornamento) e il
            // retry riusa la stessa richiesta (stesso idPendenza generato qui sotto).
            $httpClient = $this->makeHttpClient($guzzleOptions);
            // Genera idPendenza se non fornito
            $idP = trim((string)($idPendenza ?? ($payload['idPendenza'] ?? '')));
            if ($idP === '') {
                $gen = $this->generateIdPendenza($httpClient, $backofficeUrl, $idA2A, $payload);
                if (isset($gen['errors'])) {
                    return ['success' => false, 'errors' => $gen['errors']];
                }
                $idP = $gen['idPendenza'];
                if ($gen['numeroAvviso'] !== null) {
                    $payload['numeroAvviso'] = $gen['numeroAvviso'];
                }
            }

            // Ensure idPendenza is not sent in the request body: the API expects it in the URL
            if (array_key_exists('idPendenza', $payload)) {
                if (\App\Config\SettingsRepository::get('app', 'debug', 'false') === 'true') {
                    Logger::getInstance()->debug('Removed idPendenza from request body (sent in URL)', ['idPendenza' => $payload['idPendenza']]);
                }
                unset($payload['idPendenza']);
            }
            // Defensive sanitization: filter proprieta to only allowed Backoffice fields
            if (isset($payload['proprieta']) && is_array($payload['proprieta'])) {
                $allowedPropKeys = [
                    'descrizioneImporto', 'lineaTestoRicevuta1', 'lineaTestoRicevuta2',
                    'linguaSecondaria', 'linguaSecondariaCausale'
                ];
                $payload['proprieta'] = array_intersect_key($payload['proprieta'], array_flip($allowedPropKeys));
                if (empty($payload['proprieta'])) {
                    unset($payload['proprieta']);
                }
                if (\App\Config\SettingsRepository::get('app', 'debug', 'false') === 'true') {
                    Logger::getInstance()->debug('Sanitized proprieta before sending pendenza', ['proprieta' => $payload['proprieta'] ?? null]);
                }
            }
            // Remove empty string-like fields that the Backoffice enforces as non-empty
            foreach (['cartellaPagamento', 'direzione', 'divisione'] as $sf) {
                if (isset($payload[$sf]) && (!is_scalar($payload[$sf]) || trim((string)$payload[$sf]) === '')) {
                    if (\App\Config\SettingsRepository::get('app', 'debug', 'false') === 'true') {
                        Logger::getInstance()->debug('Removed empty string-like field before send', ['field' => $sf]);
                    }
                    unset($payload[$sf]);
                }
            }

            $url = rtrim($backofficeUrl, '/') . '/pendenze/' . rawurlencode($idA2A) . '/' . rawurlencode($idP);
            $username = SettingsRepository::get('govpay', 'user', '');
            $password = SettingsRepository::get('govpay', 'password', '');
            $requestOptions = [
                'headers' => ['Accept' => 'application/json'],
                'json' => $payload,
                // Override per richiesta del timeout della factory (15s): una creazione lenta ma
                // riuscita non deve diventare un errore (pendenza orfana su GovPay).
                'timeout' => self::CREATE_PUT_TIMEOUT,
            ];
            if ($username !== '' && $password !== '') {
                $requestOptions['auth'] = [$username, $password];
            }

            if (\App\Config\SettingsRepository::get('app', 'debug', 'false') === 'true') {
                Logger::getInstance()->debug('Pendenze PUT ' . $url, ['payload' => $payload]);
            }

            $resp = $httpClient->request('PUT', $url, $requestOptions);
            $code = $resp->getStatusCode();
            $body = (string)$resp->getBody();
            $data = json_decode($body, true);
            if ($code < 200 || $code >= 300) {
                // Con http_errors resta solo il 3xx (redirect mai seguiti dalla factory): fallimento
                // CON dettaglio, mai errors=[] (il percorso rate e i chiamanti che leggono solo
                // 'errors' lo prenderebbero per un successo).
                return [
                    'success' => false,
                    'idPendenza' => $idP,
                    'errors' => ['HTTP ' . $code],
                    'httpStatus' => $code,
                    'problem' => self::problemJsonFields($data),
                ];
            }
            return ['success' => true, 'idPendenza' => $idP, 'errors' => [], 'response' => $data];
        } catch (ClientException $ce) {
            $detail = '';
            $resp = $ce->getResponse();
            try {
                $stream = $resp->getBody();
                if (is_callable([$stream, 'rewind'])) {
                    try { $stream->rewind(); } catch (\Throwable $_) { }
                }
                if (is_callable([$stream, 'getContents'])) {
                    $detail = $stream->getContents();
                } else {
                    $detail = (string)$stream;
                }
            } catch (\Throwable $_) {
                try { $detail = (string)$resp->getBody(); } catch (\Throwable $_) { $detail = ''; }
            }
            $errors[] = $detail ?: $ce->getMessage();
            // Non esponiamo il raw_response alla UI; i log Guzzle con APP_DEBUG
            // contengono l'intera transazione per i debug necessari.
            $parsed = null;
            if ($detail !== '') {
                $tmp = json_decode($detail, true);
                $parsed = (json_last_error() === JSON_ERROR_NONE) ? $tmp : $detail;
            }
            return [
                'success' => false,
                'errors' => $errors,
                'response' => $parsed,
                'httpStatus' => $resp->getStatusCode(),
                'problem' => self::problemJsonFields($parsed),
            ];
        } catch (\Throwable $e) {
            $errors[] = $e->getMessage();
            $out = ['success' => false, 'errors' => $errors, 'exceptionClass' => get_class($e)];
            if ($e instanceof NetworkException || ($e instanceof RequestException && !$e instanceof ResponseException)) {
                // Errore di trasporto senza risposta HTTP: la PUT puo' essere arrivata a GovPay
                // (es. timeout cURL 28). Esito incerto: si restituisce l'idPendenza usato (e il
                // numeroAvviso per IUV vincolato) cosi' un nuovo tentativo aggiorna la stessa
                // pendenza (PUT idempotente) invece di crearne una nuova.
                $out['esitoIncerto'] = true;
                if ($e->getMessage() === GovPayClientFactory::CIRCUIT_OPEN_MESSAGE) {
                    // Rifiuto locale del circuit breaker: la PUT non e' partita (resta transitorio).
                    $out['circuitBreakerOpen'] = true;
                }
                // Guzzle 8 non espone l'errno (getHandlerContext rimosso): "cURL error N: ..." nel messaggio.
                $out['curlErrno'] = preg_match('/cURL error (\d+):/', $e->getMessage(), $m) ? (int)$m[1] : null;
                if ($idP !== '') {
                    $out['idPendenza'] = $idP;
                    if (isset($payload['numeroAvviso']) && is_scalar($payload['numeroAvviso']) && (string)$payload['numeroAvviso'] !== '') {
                        $out['numeroAvviso'] = (string)$payload['numeroAvviso'];
                    }
                }
            }
            if ($e instanceof ResponseException) {
                $out['httpStatus'] = $e->getResponse()->getStatusCode();
                try {
                    $out['problem'] = self::problemJsonFields(json_decode((string)$e->getResponse()->getBody(), true));
                } catch (\Throwable $_) {
                    $out['problem'] = [];
                }
            }
            return $out;
        }
    }

    /**
     * Assegna l'idPendenza di una nuova pendenza SENZA crearla (stessa regola di
     * sendPendenzaToBackoffice: idPendenza esplicito nel payload; IUV vincolato -> candidato
     * verificato con GET e numeroAvviso = idPendenza; altrimenti 'GIL-' + 16 hex). Serve al
     * chiamante per salvare l'id PRIMA della PUT e poi passarlo a sendPendenzaToBackoffice
     * (con payload['numeroAvviso'] = numeroAvviso), cosi' un nuovo tentativo dopo un processo
     * interrotto aggiorna la stessa pendenza (PUT idempotente) invece di crearne un'altra.
     *
     * @return array{success:true,idPendenza:string,numeroAvviso:?string}|array{success:false,errors:list<string>,exceptionClass?:string}
     */
    public function allocateIdPendenza(array $payload): array
    {
        $ctx = $this->createRequestContext();
        if (isset($ctx['errors'])) {
            return ['success' => false, 'errors' => $ctx['errors']];
        }
        $explicit = trim((string)($payload['idPendenza'] ?? ''));
        if ($explicit !== '') {
            return ['success' => true, 'idPendenza' => $explicit, 'numeroAvviso' => null];
        }
        try {
            $httpClient = $this->makeHttpClient($ctx['guzzleOptions']);
            $gen = $this->generateIdPendenza($httpClient, $ctx['backofficeUrl'], $ctx['idA2A'], $payload);
        } catch (\Throwable $e) {
            return ['success' => false, 'errors' => [$e->getMessage()], 'exceptionClass' => get_class($e)];
        }
        if (isset($gen['errors'])) {
            return ['success' => false, 'errors' => $gen['errors']];
        }
        return ['success' => true, 'idPendenza' => $gen['idPendenza'], 'numeroAvviso' => $gen['numeroAvviso']];
    }

    /**
     * URL backoffice, idA2A e opzioni mTLS per le chiamate di creazione, oppure gli errori di
     * configurazione (stessi testi di sempre).
     *
     * @return array{backofficeUrl:string,idA2A:string,guzzleOptions:array<string,mixed>}|array{errors:list<string>}
     */
    private function createRequestContext(): array
    {
        $backofficeUrl = (string)SettingsRepository::get('govpay', 'backoffice_url', '');
        $idA2A = (string)SettingsRepository::get('entity', 'id_a2a', '');
        if (empty($backofficeUrl)) {
            return ['errors' => ['GOVPAY_BACKOFFICE_URL non impostata']];
        }
        if ($idA2A === '') {
            return ['errors' => ['ID_A2A non impostata']];
        }

        $guzzleOptions = [];
        $authMethod = SettingsRepository::get('govpay', 'authentication_method', '');
        if (in_array(strtolower($authMethod), ['ssl', 'sslheader'], true)) {
            $cert = SettingsRepository::get('govpay', 'tls_cert_path', '');
            $key = SettingsRepository::get('govpay', 'tls_key_path', '');
            $keyPass = SettingsRepository::get('govpay', 'tls_key_password') ?: null;
            if (!empty($cert) && !empty($key)) {
                $guzzleOptions['cert'] = $cert;
                $guzzleOptions['ssl_key'] = $keyPass ? [$key, $keyPass] : $key;
            } else {
                return ['errors' => ['mTLS abilitato ma GOVPAY_TLS_CERT/GOVPAY_TLS_KEY non impostati']];
            }
        }
        return ['backofficeUrl' => $backofficeUrl, 'idA2A' => $idA2A, 'guzzleOptions' => $guzzleOptions];
    }

    /**
     * Genera un nuovo idPendenza: IUV vincolato (iuv_prefix della tipologia) -> candidato a 18
     * cifre verificato con GET (404/altro = libero, 200 = gia' usato, max 10 tentativi) e
     * numeroAvviso = idPendenza; altrimenti 'GIL-' + 16 hex.
     *
     * @return array{idPendenza:string,numeroAvviso:?string}|array{errors:list<string>}
     */
    private function generateIdPendenza(Client $httpClient, string $backofficeUrl, string $idA2A, array $payload): array
    {
        $idP = '';
        $iuvPrefix = null;
        $idTipoPendenza = trim((string)($payload['idTipoPendenza'] ?? ''));
        $idDominioPayload = trim((string)($payload['idDominio'] ?? SettingsRepository::get('entity', 'id_dominio', '')));
        if ($idTipoPendenza !== '' && $idDominioPayload !== '') {
            try {
                $details = (new EntrateRepository())->findDetails($idDominioPayload, $idTipoPendenza);
                $iuvPrefix = ($details['iuv_prefix'] ?? null) ?: null;
            } catch (\Throwable $_) {
                // fallback to GIL-
            }
        }

        if ($iuvPrefix !== null) {
            $chkUser = SettingsRepository::get('govpay', 'user', '');
            $chkPass = SettingsRepository::get('govpay', 'password', '');
            $chkOpts = ['headers' => ['Accept' => 'application/json'], 'http_errors' => false];
            if ($chkUser !== '' && $chkPass !== '') {
                $chkOpts['auth'] = [$chkUser, $chkPass];
            }
            $maxAttempts = 10;
            for ($attempt = 0; $attempt < $maxAttempts; $attempt++) {
                $candidate = $this->generateVincolatoId($iuvPrefix);
                $chkUrl = rtrim($backofficeUrl, '/') . '/pendenze/' . rawurlencode($idA2A) . '/' . rawurlencode($candidate);
                try {
                    $chkResp = $httpClient->request('GET', $chkUrl, $chkOpts);
                    $chkCode = $chkResp->getStatusCode();
                    if ($chkCode === 404) {
                        $idP = $candidate;
                        break;
                    } elseif ($chkCode !== 200) {
                        $idP = $candidate;
                        break;
                    }
                    // 200 = exists, try another candidate
                } catch (\Throwable $_) {
                    $idP = $candidate;
                    break;
                }
            }
            if ($idP === '') {
                return ['errors' => ['Impossibile generare ID univoco per IUV vincolato dopo ' . $maxAttempts . ' tentativi']];
            }
            return ['idPendenza' => $idP, 'numeroAvviso' => $idP];
        }

        try {
            $rand = bin2hex(random_bytes(8));
        } catch (\Throwable $_) {
            $rand = preg_replace('/[^A-Za-z0-9]/', '', uniqid());
        }
        $idPCand = 'GIL-' . substr($rand, 0, 16);
        return ['idPendenza' => (string)preg_replace('/[^A-Za-z0-9\-_]/', '-', substr($idPCand, 0, 35)), 'numeroAvviso' => null];
    }

    /**
     * Solo i campi "codice" di un ProblemJson GovPay (categoria/codice/descrizione), stringhe
     * troncate a 255. Mai 'dettaglio' ne' il resto del corpo (puo' riecheggiare dati personali).
     *
     * @return array<string,string>
     */
    public static function problemJsonFields(mixed $decoded): array
    {
        if (!is_array($decoded)) {
            return [];
        }
        $out = [];
        foreach (['categoria', 'codice', 'descrizione'] as $k) {
            if (isset($decoded[$k]) && is_scalar($decoded[$k]) && trim((string)$decoded[$k]) !== '') {
                $out[$k] = mb_substr(trim((string)$decoded[$k]), 0, 255);
            }
        }
        return $out;
    }

    /**
     * Applica la logica di arricchimento delle voci partendo da voci base (id/descrizione/importo)
     * e dai parametri avanzati forniti dal form o dalla pendenza corrente.
     */
    public function buildVociWithAccounting(array $baseVoci, array $params, ?array $currentPendenza, array &$errors, ?array &$warnings = null): array
    {
        if ($warnings === null) {
            $warnings = [];
        }
        $idDominioUsed = (string)($params['idDominio'] ?? '');
        if ($idDominioUsed === '' && is_array($currentPendenza) && isset($currentPendenza['idDominio'])) {
            $idDominioUsed = (string)$currentPendenza['idDominio'];
        }
        if ($idDominioUsed === '') {
            $idDominioUsed = (string)(SettingsRepository::get('entity', 'id_dominio', ''));
        }

        $idTipo = trim((string)($params['idTipoPendenza'] ?? ''));
        if ($idTipo === '' && is_array($currentPendenza)) {
            $idTipo = $this->extractIdTipoFromPendenza($currentPendenza);
        }
        $bolloIdTipo = SettingsRepository::get('frontoffice', 'bollo_tipo_pendenza', '') ?: 'BOLLOT';
        $isBolloTipo = ($idTipo !== '' && strcasecmp($idTipo, $bolloIdTipo) === 0);

        $details = null;
        if ($idDominioUsed !== '' && $idTipo !== '') {
            try {
                $repo = new EntrateRepository();
                $details = $repo->findDetails($idDominioUsed, $idTipo);
            } catch (\Throwable $_) {
                $details = null;
            }
        }

        $existingAccounting = $this->extractAccountingDefaultsFromPendenza($currentPendenza);
        $finalIban = '';
        $finalCodEntrata = '';
        $finalTipoBollo = '';
        $finalTipoContabilita = '';

        if ($details) {
            if (!empty($details['iban_accredito'])) $finalIban = $details['iban_accredito'];
            if (!empty($details['codice_contabilita'])) $finalCodEntrata = $details['codice_contabilita'];
            if (!empty($details['tipo_bollo'])) $finalTipoBollo = $details['tipo_bollo'];
            if (!empty($details['tipo_contabilita'])) $finalTipoContabilita = $details['tipo_contabilita'];
        }

        if ($finalIban === '' && isset($existingAccounting['ibanAccredito'])) {
            $finalIban = (string)$existingAccounting['ibanAccredito'];
        }
        if ($finalCodEntrata === '' && isset($existingAccounting['codiceContabilita'])) {
            $finalCodEntrata = (string)$existingAccounting['codiceContabilita'];
        }
        if ($finalCodEntrata === '' && isset($existingAccounting['codEntrata'])) {
            $finalCodEntrata = (string)$existingAccounting['codEntrata'];
        }
        if ($finalTipoBollo === '' && isset($existingAccounting['tipoBollo'])) {
            $finalTipoBollo = (string)$existingAccounting['tipoBollo'];
        }
        if ($finalTipoContabilita === '' && isset($existingAccounting['tipoContabilita'])) {
            $finalTipoContabilita = (string)$existingAccounting['tipoContabilita'];
        }

        if (array_key_exists('ibanAccredito', $params)) {
            $finalIban = trim((string)$params['ibanAccredito']);
        }
        if (array_key_exists('codiceContabilita', $params)) {
            $finalCodEntrata = trim((string)$params['codiceContabilita']);
        } elseif (array_key_exists('codEntrata', $params)) {
            $finalCodEntrata = trim((string)$params['codEntrata']);
        }
        if (array_key_exists('tipoBollo', $params)) {
            $finalTipoBollo = trim((string)$params['tipoBollo']);
        }
        if (array_key_exists('tipoContabilita', $params)) {
            $finalTipoContabilita = trim((string)$params['tipoContabilita']);
        }
        $finalTipoBollo = $this->normalizeTipoBolloForBackoffice($finalTipoBollo);

        $hasBolloSignals = $isBolloTipo;
        if (!$hasBolloSignals) {
            foreach ($baseVoci as $voce) {
                if (!is_array($voce)) {
                    continue;
                }
                if (!empty($voce['tipoBollo']) || !empty($voce['hashDocumento']) || !empty($voce['provinciaResidenza'])) {
                    $hasBolloSignals = true;
                    break;
                }
            }
        }
        if ($hasBolloSignals && $finalTipoBollo === '') {
            $finalTipoBollo = '01';
        }

        $hasUserOverrideCodEntrata = array_key_exists('codiceContabilita', $params) || array_key_exists('codEntrata', $params);
        if (!$hasUserOverrideCodEntrata && $idTipo !== '') {
            $finalCodEntrata = (string)$idTipo;
        } elseif ($finalCodEntrata === '' && $idTipo !== '') {
            $finalCodEntrata = (string)$idTipo;
        }

        $codPattern = '/^[A-Za-z0-9\-_.]{1,35}$/';
        if ($finalCodEntrata !== '' && !preg_match($codPattern, $finalCodEntrata)) {
            $orig = $finalCodEntrata;
            $sanitized = preg_replace('/[^A-Za-z0-9\-_.]/', '', $orig);
            $sanitized = substr($sanitized, 0, 35);
            if ($sanitized !== '') {
                Logger::getInstance()->warning("codiceContabilita sanitizzato per invio: '{$orig}' -> '{$sanitized}'", ['idTipo' => $idTipo, 'idDominio' => $idDominioUsed]);
                $warnings[] = "Il valore codiceContabilita '{$orig}' non è valido per l'API e verrà inviato come '{$sanitized}' (caratteri non validi rimossi).";
                $finalCodEntrata = $sanitized;
            } else {
                $errors[] = 'Il valore [' . $orig . '] del campo codiceContabilita non rispetta il pattern richiesto: (^[a-zA-Z0-9\-_\.]{1,35}$)';
            }
        }

        $voiceMode = null; // 'bollo'|'entrata'|'riferimento'
        if ($finalTipoBollo !== '') {
            $voiceMode = 'bollo';
        } else {
            $hasEntrata = ($finalIban !== '' && $finalTipoContabilita !== '' && $finalCodEntrata !== '');
            if ($hasEntrata) {
                $voiceMode = 'entrata';
                Logger::getInstance()->info('Entrata completa trovata: invio Entrata', ['idTipo' => $idTipo, 'idDominio' => $idDominioUsed, 'iban' => $finalIban, 'tipoContabilita' => $finalTipoContabilita, 'codiceContabilita' => $finalCodEntrata]);
                $warnings[] = 'La tipologia contiene dati completi di contabilita: verrà inviata una Entrata completa.';
            } elseif ($finalCodEntrata !== '') {
                $voiceMode = 'riferimento';
                Logger::getInstance()->info('Fallback a RiferimentoEntrata: invio codEntrata', ['idTipo' => $idTipo, 'idDominio' => $idDominioUsed, 'codEntrata' => $finalCodEntrata]);
                $warnings[] = 'La tipologia non contiene dati completi di Entrata: verrà inviato un riferimento alla entrata (RiferimentoEntrata).';
            }
        }

        if ($voiceMode === null) {
            $errors[] = 'Per la voce è necessario inviare o i dati completi di Entrata (IBAN, tipoContabilita, codiceContabilita), o il riferimento alla entrata (codEntrata), o i dati di Bollo. Configura la tipologia o inserisci i valori nei campi avanzati.';
            return [];
        }

        if ($voiceMode === 'bollo') {
            $defaultProvincia = strtoupper(trim((string)($params['provinciaResidenza'] ?? '')));
            if ($defaultProvincia === '') {
                $hasProvincia = false;
                foreach ($baseVoci as $voce) {
                    if (is_array($voce) && trim((string)($voce['provinciaResidenza'] ?? '')) !== '') {
                        $hasProvincia = true;
                        break;
                    }
                }
                if (!$hasProvincia) {
                    $errors[] = 'Per la marca da bollo è obbligatoria la provincia di residenza (2 lettere, es. PE, RM).';
                    return [];
                }
            }
        }

        $builtVoci = [];
        foreach (array_values($baseVoci) as $idx => $voceBase) {
            if (!is_array($voceBase)) {
                continue;
            }
            $idVoce = trim((string)($voceBase['idVocePendenza'] ?? ''));
            if ($idVoce === '') {
                $idVoce = (string)($idx + 1);
            }
            $descrizione = trim((string)($voceBase['descrizione'] ?? ''));
            $importo = $this->normalizeImporto($voceBase['importo'] ?? 0.0);
            $nv = [
                'idVocePendenza' => $idVoce,
                'descrizione' => $descrizione,
                'importo' => $importo,
            ];
            if ($voiceMode === 'bollo') {
                if ($finalTipoBollo !== '') {
                    $nv['tipoBollo'] = $finalTipoBollo;
                }
                $nv['hashDocumento'] = !empty($voceBase['hashDocumento'])
                    ? (string)$voceBase['hashDocumento']
                    : base64_encode(hash('sha256', $descrizione . '|' . $idVoce . '|' . uniqid('', true), true));
                $prov = !empty($voceBase['provinciaResidenza']) ? $voceBase['provinciaResidenza'] : ($params['provinciaResidenza'] ?? '');
                $prov = strtoupper(trim((string)$prov));
                if ($prov === '') {
                    $errors[] = "Voce '{$idVoce}' priva di provinciaResidenza: obbligatoria per la marca da bollo.";
                    continue;
                }
                $nv['provinciaResidenza'] = $prov;
            } elseif ($voiceMode === 'entrata') {
                $nv['ibanAccredito'] = $finalIban;
                $nv['tipoContabilita'] = $finalTipoContabilita;
                $nv['codiceContabilita'] = $finalCodEntrata;
            } elseif ($voiceMode === 'riferimento') {
                $nv['codEntrata'] = $finalCodEntrata;
            }
            $builtVoci[] = $nv;
        }

        return $builtVoci;
    }

    private function normalizeTipoBolloForBackoffice(?string $tipoBollo): string
    {
        $value = trim((string)$tipoBollo);
        return ($value === '01' || strcasecmp($value, 'Imposta di bollo') === 0) ? '01' : $value;
    }

    /**
     * Normalizza l'input delle voci provenienti dal form o dalla pendenza corrente.
     */
    private function normalizeVociInput(array $rawVoci, string $defaultDescrizione, float $defaultImporto): array
    {
        $normalized = [];
        $counter = 0;
        foreach ($rawVoci as $idx => $voceRaw) {
            if (!is_array($voceRaw)) {
                continue;
            }
            $idVoce = trim((string)($voceRaw['idVocePendenza'] ?? $voceRaw['id_voce_pendenza'] ?? ''));
            if ($idVoce === '') {
                $idVoce = (string)($counter + 1);
            }
            $descrizione = trim((string)($voceRaw['descrizione'] ?? $voceRaw['desc'] ?? ''));
            if ($descrizione === '') {
                $descrizione = $defaultDescrizione;
            }
            $importo = $this->normalizeImporto($voceRaw['importo'] ?? ($voceRaw['importoVoce'] ?? $defaultImporto));
            if ($importo <= 0 && $defaultImporto > 0) {
                $importo = $defaultImporto;
            }
            $normalized[] = [
                'idVocePendenza' => $idVoce,
                'descrizione' => $descrizione,
                'importo' => $importo,
            ];
            $counter++;
        }
        return $normalized;
    }

    private function normalizeImporto($value): float
    {
        if (is_numeric($value)) {
            return (float)$value;
        }
        $stringValue = (string)$value;
        $normalized = str_replace(',', '.', $stringValue);
        return is_numeric($normalized) ? (float)$normalized : 0.0;
    }

    private function extractLatestRtEntry(mixed $rtData): ?array
    {
        if (!is_array($rtData) || $rtData === []) {
            return null;
        }

        if (array_is_list($rtData)) {
            $last = end($rtData);
            return is_array($last) ? $last : null;
        }

        return $rtData;
    }

    private function buildReceiptPathLookup(array $pendenza): array
    {
        $lookup = [];
        $voci = $pendenza['voci'] ?? null;
        if (!is_array($voci)) {
            return $lookup;
        }

        foreach ($voci as $voce) {
            if (!is_array($voce) || !isset($voce['riscossioni']) || !is_array($voce['riscossioni'])) {
                continue;
            }
            foreach ($voce['riscossioni'] as $riscossione) {
                if (!is_array($riscossione)) {
                    continue;
                }
                $iur = trim((string)($riscossione['iur'] ?? ''));
                $rppPath = trim((string)($riscossione['rpp'] ?? ''));
                if ($iur !== '' && $rppPath !== '' && !isset($lookup[$iur])) {
                    $lookup[$iur] = $rppPath;
                }
            }
        }

        return $lookup;
    }

    private function normalizePaymentAttempts(?array $pendenza, string $defaultIdDominio): array
    {
        if (!is_array($pendenza)) {
            return [];
        }

        $rawAttempts = $pendenza['rpp'] ?? null;
        if (!is_array($rawAttempts)) {
            return [];
        }

        $receiptPathLookup = $this->buildReceiptPathLookup($pendenza);
        $fallbackIuv = trim((string)($pendenza['iuvPagamento'] ?? $pendenza['numeroAvviso'] ?? ''));
        $fallbackDomainId = trim((string)($pendenza['dominio']['idDominio'] ?? $defaultIdDominio));
        $attempts = [];

        foreach ($rawAttempts as $rr) {
            if (!is_array($rr)) {
                continue;
            }

            $selectedRt = $this->extractLatestRtEntry($rr['rt'] ?? null);

            $idPago = $this->extractStringByPath($rr, ['rpt', 'datiVersamento', 'codiceContestoPagamento']);
            if ($idPago === '') {
                $idPago = $this->extractStringByPath($rr, ['rpt', 'creditorReferenceId']);
            }
            if ($idPago === '' && is_array($selectedRt)) {
                $idPago = $this->extractStringByPath($selectedRt, ['receiptId']);
            }

            $combinedTs = '';
            $dataExec = $this->extractStringByPath($rr, ['rpt', 'datiVersamento', 'dataEsecuzionePagamento']);
            if ($dataExec !== '') {
                try {
                    $datePart = (new \DateTimeImmutable($dataExec))->format('Y-m-d');
                    $oraMsg = $this->extractStringByPath($rr, ['rpt', 'dataOraMessaggioRichiesta']);
                    $timePart = '00:00:00';
                    if ($oraMsg !== '') {
                        $timePart = (new \DateTimeImmutable($oraMsg))->format('H:i:s');
                    }
                    $combinedTs = $datePart . ' ' . $timePart;
                } catch (\Throwable $_) {
                    $combinedTs = $dataExec;
                }
            }
            if ($combinedTs === '' && is_array($selectedRt)) {
                $combinedTs = $this->extractStringByPath($selectedRt, ['paymentDateTime']);
            }
            // Nessun ripiego su rpt.dueDate / pendenza.dataUltimoAggiornamento / dataCaricamento:
            // sono date della pendenza, non del tentativo. Il modello nuovo (paGetPayment) non
            // espone un timestamp del tentativo nel JSON rpp: meglio "—" che una data falsa.

            $importoRaw = '';
            if (isset($rr['rpt']['datiVersamento']['importoTotaleDaVersare'])) {
                $importoRaw = (string)$rr['rpt']['datiVersamento']['importoTotaleDaVersare'];
            }
            if ($importoRaw === '' && isset($selectedRt['datiPagamento']['importoTotalePagato'])) {
                $importoRaw = (string)$selectedRt['datiPagamento']['importoTotalePagato'];
            }
            if ($importoRaw === '') {
                $importoRaw = $this->extractStringByPath($rr, ['rpt', 'datiVersamento', 'datiSingoloVersamento', 0, 'importoSingoloVersamento']);
            }
            if ($importoRaw === '') {
                $importoRaw = $this->extractStringByPath($rr, ['rpt', 'paymentAmount']);
            }
            if ($importoRaw === '' && is_array($selectedRt)) {
                $importoRaw = $this->extractStringByPath($selectedRt, ['paymentAmount']);
            }
            if ($importoRaw === '') {
                $importoRaw = $this->extractStringByPath($rr, ['pendenza', 'importo']);
            }
            $importo = $importoRaw !== '' ? $this->normalizeImporto($importoRaw) : null;

            $abi = '';
            if (is_array($selectedRt)) {
                $abi = $this->extractStringByPath($selectedRt, ['istitutoAttestante', 'identificativoUnivocoAttestante', 'codiceIdentificativoUnivoco']);
                if ($abi === '') {
                    $abi = $this->extractStringByPath($selectedRt, ['idPSP']);
                }
            }

            $istituto = '';
            if (is_array($selectedRt)) {
                $istituto = $this->extractStringByPath($selectedRt, ['istitutoAttestante', 'denominazioneAttestante']);
                if ($istituto === '') {
                    $istituto = $this->extractStringByPath($selectedRt, ['PSPCompanyName']);
                }
            }

            $stato = '';
            if (is_array($selectedRt)) {
                $stato = $this->extractStringByPath($selectedRt, ['datiPagamento', 'datiSingoloPagamento', 0, 'esitoSingoloPagamento']);
            }
            if ($stato === '') {
                $stato = trim((string)($rr['stato'] ?? ''));
            }
            if ($stato === '' && is_array($selectedRt)) {
                $stato = $this->extractStringByPath($selectedRt, ['outcome']);
            }

            $iuv = '';
            if (is_array($selectedRt)) {
                $iuv = $this->extractStringByPath($selectedRt, ['datiPagamento', 'identificativoUnivocoVersamento']);
                if ($iuv === '') {
                    $iuv = $this->extractStringByPath($selectedRt, ['noticeNumber']);
                }
                if ($iuv === '') {
                    $iuv = $this->extractStringByPath($selectedRt, ['creditorReferenceId']);
                }
            }
            if ($iuv === '') {
                $iuv = $this->extractStringByPath($rr, ['rpt', 'datiVersamento', 'identificativoUnivocoVersamento']);
            }
            if ($iuv === '') {
                $iuv = $this->extractStringByPath($rr, ['rpt', 'creditorReferenceId']);
            }
            if ($iuv === '') {
                $iuv = $this->extractStringByPath($rr, ['pendenza', 'iuvAvviso']);
            }
            if ($iuv === '') {
                $iuv = $fallbackIuv;
            }

            $idDom = $this->extractStringByPath($rr, ['rpt', 'dominio', 'identificativoDominio']);
            if ($idDom === '') {
                $idDom = $fallbackDomainId;
            }

            $receiptMatchId = '';
            if (is_array($selectedRt)) {
                $receiptMatchId = $this->extractStringByPath($selectedRt, ['receiptId']);
            }
            if ($receiptMatchId === '') {
                $receiptMatchId = $idPago;
            }
            $rppPath = $receiptMatchId !== '' ? ($receiptPathLookup[$receiptMatchId] ?? '') : '';

            $iur = '';
            if (is_array($selectedRt)) {
                $iur = $this->extractStringByPath($selectedRt, ['receiptId']);
                if ($iur === '') {
                    $iur = $this->extractStringByPath($selectedRt, ['datiPagamento', 'datiSingoloPagamento', 0, 'identificativoUnivocoRiscossione']);
                    if ($iur === '0') {
                        $iur = '';
                    }
                }
            }

            $displayId = '';
            if (is_array($selectedRt)) {
                $displayId = $iur !== '' ? $iur : ($idPago !== '' ? $idPago : $iuv);
            }

            $attempts[] = [
                'display_id' => $displayId,
                'timestamp' => $combinedTs,
                'state' => $stato,
                'state_detail' => trim((string)($rr['dettaglioStato'] ?? '')),
                'amount' => $importo,
                'abi' => $abi,
                'institution' => $istituto,
                'receipt_path' => $rppPath,
                'domain_id' => $idDom,
            ];
        }

        return $attempts;
    }

    private function parseOptionalPositiveDays(mixed $value, string $label, array &$errors): ?int
    {
        $raw = trim((string)($value ?? ''));
        if ($raw === '') {
            return null;
        }
        if (!ctype_digit($raw) || (int)$raw <= 0) {
            $errors[] = $label . ' non valido: usare un intero maggiore di 0';
            return null;
        }
        return (int)$raw;
    }

    private function isValidIsoDate(string $value): bool
    {
        $date = \DateTimeImmutable::createFromFormat('Y-m-d', $value);
        return $date instanceof \DateTimeImmutable && $date->format('Y-m-d') === $value;
    }

    private function formatDateFromTodayOffset(int $days): string
    {
        return (new \DateTimeImmutable('today'))->modify('+' . $days . ' days')->format('Y-m-d');
    }

    private function extractAccountingDefaultsFromPendenza(?array $pendenza): array
    {
        if (!is_array($pendenza)) {
            return [];
        }
        $voci = $pendenza['voci'] ?? null;
        if (!is_array($voci)) {
            return [];
        }
        foreach ($voci as $voce) {
            if (!is_array($voce)) {
                continue;
            }
            $candidate = [
                'ibanAccredito' => $voce['ibanAccredito'] ?? ($voce['contabilita']['ibanAccredito'] ?? ''),
                'codiceContabilita' => $voce['codiceContabilita'] ?? ($voce['contabilita']['codiceContabilita'] ?? ''),
                'codEntrata' => $voce['codEntrata'] ?? ($voce['contabilita']['codEntrata'] ?? ''),
                'tipoContabilita' => $voce['tipoContabilita'] ?? ($voce['contabilita']['tipoContabilita'] ?? ''),
                'tipoBollo' => $voce['tipoBollo'] ?? '',
            ];
            $hasValue = false;
            foreach ($candidate as $val) {
                if ($val !== '') {
                    $hasValue = true;
                    break;
                }
            }
            if ($hasValue) {
                return $candidate;
            }
        }
        return [];
    }

    private function extractIdTipoFromPendenza(array $pendenza): string
    {
        if (isset($pendenza['idTipoPendenza'])) {
            return (string)$pendenza['idTipoPendenza'];
        }
        if (isset($pendenza['tipo']['idTipoPendenza'])) {
            return (string)$pendenza['tipo']['idTipoPendenza'];
        }
        if (isset($pendenza['tipoPendenza']['idTipoPendenza'])) {
            return (string)$pendenza['tipoPendenza']['idTipoPendenza'];
        }
        return '';
    }

    private function splitPersonaFisicaAnagrafica(string $fullName, ?string $codiceFiscale = null): array
    {
        $normalized = trim(preg_replace('/\s+/', ' ', $fullName));
        if ($normalized === '') {
            return ['', ''];
        }
        $parts = preg_split('/\s+/', $normalized);
        if (!$parts || count($parts) === 0) {
            return ['', $normalized];
        }
        if (count($parts) === 1) {
            return ['', $parts[0]];
        }
        $tokens = $parts;
        $tokenCount = count($tokens);
        $defaultCognome = $tokens[$tokenCount - 1];
        $defaultNomeTokens = array_slice($tokens, 0, $tokenCount - 1);
        $defaultNome = implode(' ', $defaultNomeTokens);

        $cfSurnameBlock = null;
        $cf = strtoupper(trim((string)$codiceFiscale));
        if ($cf !== '' && preg_match('/^[A-Z0-9]{16}$/', $cf)) {
            $cfSurnameBlock = substr($cf, 0, 3);
        }

        if ($cfSurnameBlock !== null) {
            for ($len = 1; $len <= $tokenCount; $len++) {
                $candidateTokens = array_slice($tokens, $tokenCount - $len, $len);
                $candidate = implode(' ', $candidateTokens);
                $block = $this->computeCfBlock($candidate, false);
                if ($block === $cfSurnameBlock) {
                    $nomeTokens = array_slice($tokens, 0, $tokenCount - $len);
                    return [trim(implode(' ', $nomeTokens)), trim($candidate)];
                }
            }
        }

        return [trim($defaultNome), trim($defaultCognome)];
    }

    private function computeCfBlock(string $value, bool $isName): string
    {
        $ascii = $this->normalizeAsciiUpper($value);
        $filtered = preg_replace('/[^A-Z]/', '', $ascii) ?? '';
        $consonants = preg_replace('/[AEIOU]/', '', $filtered);
        $vowels = preg_replace('/[^AEIOU]/', '', $filtered);
        $block = '';
        if ($isName) {
            if (strlen((string)$consonants) >= 4) {
                $block = $consonants[0] . $consonants[2] . $consonants[3];
            } else {
                $block = substr((string)$consonants, 0, 3);
            }
        } else {
            $block = substr((string)$consonants, 0, 3);
        }
        if (strlen($block) < 3) {
            $block .= substr((string)$vowels, 0, 3 - strlen($block));
        }
        while (strlen($block) < 3) {
            $block .= 'X';
        }
        return $block;
    }

    private function normalizeAsciiUpper(string $value): string
    {
        $trimmed = trim($value);
        if ($trimmed === '') {
            return '';
        }
        if (function_exists('iconv')) {
            $tmp = @iconv('UTF-8', 'ASCII//TRANSLIT', $trimmed);
            if ($tmp !== false) {
                $trimmed = $tmp;
            }
        }
        return strtoupper($trimmed);
    }

    /** Numero avviso dalla risposta PUT GovPay (formati osservati). */
    private static function estraiNumeroAvviso(mixed $resp): ?string
    {
        if (!is_array($resp)) {
            return null;
        }
        foreach ([
            $resp['numeroAvviso'] ?? null,
            $resp['numero_avviso'] ?? null,
            $resp['pendenza']['numeroAvviso'] ?? null,
            $resp['pendenza']['numero_avviso'] ?? null,
            $resp['avvisi'][0]['numeroAvviso'] ?? null,
        ] as $v) {
            if (!empty($v)) {
                return (string)$v;
            }
        }
        return null;
    }

    /**
     * Payload GovPay della rata unica di una rateizzazione a scelta: stesso documento delle rate
     * ma senza documento.rata (= unica soluzione), importo totale, voci originali non ripartite.
     * Date: $scadenza se valida (Y-m-d), altrimenti quelle della rata 1.
     *
     * @param array<string,mixed> $merged payload base del piano (con marker in datiAllegati)
     * @param array<string,mixed> $orig parametri originali del form
     * @param array<int|string,mixed> $parts rate dal form
     * @param array<mixed> $errors messaggi d'errore (stringhe), riempito per riferimento
     * @return array<string,mixed>
     */
    private function buildRataUnicaPayload(array $merged, array $orig, array $parts, string $idTipo, float $totale, string $scadenza, array &$errors): array
    {
        $ru = $merged;
        $ru['idTipoPendenza'] = $idTipo;
        $ru['importo'] = $totale;
        $causale = trim((string)($orig['causale'] ?? 'Pagamento rateizzato'));
        $ru['causale'] = $causale . ' (Rata unica)';
        $doc = is_array($ru['documento'] ?? null) ? $ru['documento'] : [];
        unset($doc['rata']);
        $doc['descrizione'] = $causale . ' (Rate ' . count($parts) . ')';
        $ru['documento'] = $doc;

        $first = is_array(reset($parts)) ? reset($parts) : [];
        if ($scadenza !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $scadenza) === 1) {
            $ru['dataValidita'] = $scadenza;
            $ru['dataScadenza'] = $scadenza;
        } else {
            $dv = (string)($first['dataValidita'] ?? ($first['data_validita'] ?? ''));
            $ds = (string)($first['dataScadenza'] ?? ($first['data_scadenza'] ?? ''));
            if ($dv !== '') $ru['dataValidita'] = $dv;
            if ($ds !== '') $ru['dataScadenza'] = $ds;
        }

        $idDominio = (string)($ru['idDominio'] ?? SettingsRepository::get('entity', 'id_dominio', ''));
        $voci = $this->buildVociForInsertionFromMerged($ru, is_array($ru['voci'] ?? null) ? $ru['voci'] : [], $idDominio, $errors);
        if ($voci === []) {
            $errors[] = 'Nessuna voce definita.';
            return $ru;
        }
        $voci = array_values($voci);
        $basis = [];
        foreach ($voci as $i => $v) {
            $basis[] = (int)round((float)str_replace(',', '.', (string)($v['importo'] ?? 0)) * 100);
            $desc = trim((string)preg_replace('/\s*\(Rata \d+ di \d+\)$/', '', (string)($v['descrizione'] ?? $causale)));
            $voci[$i]['descrizione'] = $desc . ' (Rata unica)';
        }
        // Voci che non sommano al totale: ripartizione proporzionale in centesimi, come per le rate.
        $totaleCents = (int)round($totale * 100);
        if (array_sum($basis) !== $totaleCents) {
            foreach (\App\Services\RateizzazioneSceltaService::allocaCentesimi($basis, $totaleCents) as $i => $c) {
                $voci[$i]['importo'] = $c / 100.0;
            }
        }
        $ru['voci'] = $voci;
        return $ru;
    }

    /**
     * Sanitizza il payload di una singola pendenza del piano rateale (rata o rata unica)
     * prima della PUT GovPay: bollo, soggettoPagatore, campi stringa, proprieta, chiavi ammesse.
     * idPendenza escluso (va solo nell'URL).
     *
     * @param array<string,mixed> $single
     * @return array<string,mixed>
     */
    private function preparaPayloadRata(array $single): array
    {
        // Sanitize top-level keys to avoid sending UI-only parameters (es. 'return')
        $allowed = [
            'idTipoPendenza','idDominio','causale','importo','annoRiferimento',
            'soggettoPagatore','voci','documento','proprieta','allegati',
            'dataValidita','dataScadenza','direzione','divisione','cartellaPagamento',
            'numeroAvviso','tassonomia','dataPromemoriaScadenza','idUnitaOperativa',
            'dataCaricamento','datiAllegati','tassonomiaAvviso','dataNotificaAvviso',
            'nome'
        ];
        $bolloIdTipo = SettingsRepository::get('frontoffice', 'bollo_tipo_pendenza', '') ?: 'BOLLOT';
        $isBollo = strcasecmp((string)($single['idTipoPendenza'] ?? ''), $bolloIdTipo) === 0;
        if ($isBollo) {
            $single['tassonomiaAvviso'] = 'Imposte e tasse';
            if (empty($single['dataValidita'])) {
                $single['dataValidita'] = date('Y-m-d');
            }
            if (empty($single['dataScadenza'])) {
                $single['dataScadenza'] = (new \DateTimeImmutable('today'))->modify('+15 days')->format('Y-m-d');
            }
        }

        // Normalizza il soggettoPagatore: unisci nome+anagrafica e rimuovi 'nome'
        if (isset($single['soggettoPagatore']) && is_array($single['soggettoPagatore'])) {
            $s = $single['soggettoPagatore'];
            $tipo = strtoupper((string)($s['tipo'] ?? 'F'));
            $anag = trim((string)($s['anagrafica'] ?? ''));
            $nome = trim((string)($s['nome'] ?? ''));

            if ($tipo === 'F') {
                $full = trim(($nome !== '' ? $nome . ' ' : '') . $anag);
                $s['anagrafica'] = $full !== '' ? $full : $anag;
            } else {
                $s['anagrafica'] = $anag;
            }
            // Email: keep only if scalar and valid
            if (array_key_exists('email', $s)) {
                $raw = $s['email'];
                if (!is_scalar($raw) || trim((string)$raw) === '' || filter_var(trim((string)$raw), FILTER_VALIDATE_EMAIL) === false) {
                    unset($s['email']);
                } else {
                    $s['email'] = trim((string)$raw);
                }
            }
            // Cellulare: keep only scalar non-empty
            if (array_key_exists('cellulare', $s)) {
                $raw = $s['cellulare'];
                if (!is_scalar($raw) || trim((string)$raw) === '') {
                    unset($s['cellulare']);
                } else {
                    $s['cellulare'] = trim((string)$raw);
                }
            }
            if (isset($s['nome'])) unset($s['nome']);
            $single['soggettoPagatore'] = $s;
        }

        // Rimuoviamo campi che possono essere passati come array vuoto dalla UI
        // e che il Backoffice si aspetta come stringhe (es. cartellaPagamento).
        $stringFields = ['cartellaPagamento', 'direzione', 'divisione'];
        foreach ($stringFields as $sf) {
            if (!array_key_exists($sf, $single)) continue;
            $val = $single[$sf];
            if (!is_scalar($val) || trim((string)$val) === '') {
                unset($single[$sf]);
            } else {
                $single[$sf] = trim((string)$val);
            }
        }

        // Sanitize 'proprieta' per evitare di inviare campi non supportati
        if (isset($single['proprieta']) && is_array($single['proprieta'])) {
            $allowedPropKeys = [
                'descrizioneImporto', 'lineaTestoRicevuta1', 'lineaTestoRicevuta2',
                'linguaSecondaria', 'linguaSecondariaCausale'
            ];
            $single['proprieta'] = array_intersect_key($single['proprieta'], array_flip($allowedPropKeys));
            if (empty($single['proprieta'])) {
                unset($single['proprieta']);
            }
        }

        // idPendenza non e' tra le chiavi ammesse: va solo nell'URL
        return array_intersect_key($single, array_flip($allowed));
    }

    /**
     * Costruisce le voci per l'inserimento applicando la logica DB-first.
     * Restituisce le voci normalizzate e popola $errors se ci sono problemi.
     */
    private function buildVociForInsertionFromMerged(array $merged, array $voci, string $idDominio, array &$errors = []): array
    {
        $out = [];
        $repo = null;
        try { $repo = new EntrateRepository(); } catch (\Throwable $_) { $repo = null; }
        foreach ($voci as $v) {
            $vv = $v;
            if (isset($vv['importo'])) {
                $vv['importo'] = is_numeric(str_replace(',', '.', (string)$vv['importo'])) ? (float)str_replace(',', '.', (string)$vv['importo']) : 0.0;
            } else {
                $vv['importo'] = 0.0;
            }

            $vv['idVocePendenza'] = trim((string)($vv['idVocePendenza'] ?? ($vv['id_voce_pendenza'] ?? '')));

            // DB-first: try to get defaults
            $details = null;
            if ($repo !== null && $idDominio !== '' && !empty($merged['idTipoPendenza'] ?? null)) {
                try { $details = $repo->findDetails($idDominio, (string)$merged['idTipoPendenza']); } catch (\Throwable $_) { $details = null; }
            }
            $finalIban = '';
            $finalCodEntrata = '';
            $finalTipoBollo = '';
            $finalTipoContabilita = '';
            if ($details) {
                if (!empty($details['iban_accredito'])) $finalIban = $details['iban_accredito'];
                if (!empty($details['codice_contabilita'])) $finalCodEntrata = $details['codice_contabilita'];
                if (!empty($details['tipo_bollo'])) $finalTipoBollo = $details['tipo_bollo'];
                if (!empty($details['tipo_contabilita'])) $finalTipoContabilita = $details['tipo_contabilita'];
            }
            if (empty($finalIban) && !empty($merged['ibanAccredito'])) $finalIban = $merged['ibanAccredito'];
            if (empty($finalCodEntrata) && (!empty($merged['codiceContabilita']) || !empty($merged['codEntrata']))) $finalCodEntrata = $merged['codiceContabilita'] ?? $merged['codEntrata'] ?? '';
            if ($merged['idTipoPendenza'] ?? '') {
                $finalCodEntrata = (string)$merged['idTipoPendenza'];
            }
            if (empty($finalTipoBollo) && !empty($merged['tipoBollo'])) $finalTipoBollo = $merged['tipoBollo'];
            if (empty($finalTipoContabilita) && !empty($merged['tipoContabilita'])) $finalTipoContabilita = $merged['tipoContabilita'];
            $finalTipoBollo = $this->normalizeTipoBolloForBackoffice($finalTipoBollo);

            $voiceMode = null;
            if ($finalTipoBollo !== '') {
                $voiceMode = 'bollo';
            } else {
                $hasEntrata = ($finalIban !== '' && $finalTipoContabilita !== '' && $finalCodEntrata !== '');
                if ($hasEntrata) $voiceMode = 'entrata';
                elseif ($finalCodEntrata !== '') $voiceMode = 'riferimento';
                else $voiceMode = null;
            }
            if ($voiceMode === 'bollo') {
                $vv['tipoBollo'] = $finalTipoBollo;
                $vv['hashDocumento'] = !empty($vv['hashDocumento'])
                    ? (string)$vv['hashDocumento']
                    : base64_encode(hash('sha256', ($vv['descrizione'] ?? '') . '|' . $vv['idVocePendenza'] . '|' . uniqid('', true), true));
                $prov = !empty($vv['provinciaResidenza']) ? $vv['provinciaResidenza'] : ($merged['provinciaResidenza'] ?? '');
                if ($prov !== '') {
                    $vv['provinciaResidenza'] = strtoupper(trim((string)$prov));
                }
            } elseif ($voiceMode === 'entrata') {
                $vv['ibanAccredito'] = $finalIban;
                $vv['tipoContabilita'] = $finalTipoContabilita;
                $vv['codiceContabilita'] = $finalCodEntrata;
            } elseif ($voiceMode === 'riferimento') {
                $vv['codEntrata'] = $finalCodEntrata;
            } else {
                $errors[] = "Voce '{$vv['idVocePendenza']}' priva di informazioni di contabilita' (IBAN+tipoContabilita+codiceContabilita o codEntrata o tipoBollo).";
            }
            $out[] = $vv;
        }
        return $out;
    }

    /**
     * Recupera i dettagli di una pendenza dal Backoffice per ottenere campi come numeroAvviso
     */
    // (no longer needed) fetchPendenzaDetailFromBackoffice removed

    /**
     * Crea un Guzzle client con TLS, retry su cURL 35 e Connection:close.
     * Delega a GovPayClientFactory — unica implementazione condivisa.
     */
    protected function makeHttpClient(array $guzzleOptions = []): Client
    {
        return GovPayClientFactory::makeBackofficeClient($guzzleOptions);
    }

    /**
     * Helper: call Backoffice /pendenze endpoint with given query parameters
     * Returns decoded response array or throws on error.
     *
     * @param array $query
     * @return array
     * @throws \Throwable
     */
    public function callBackofficeFindPendenze(array $query): array
    {
        $backofficeUrl = SettingsRepository::get('govpay', 'backoffice_url', '');
        if (empty($backofficeUrl)) {
            throw new \RuntimeException('Variabile GOVPAY_BACKOFFICE_URL non impostata');
        }

        $username = SettingsRepository::get('govpay', 'user', '');
        $password = SettingsRepository::get('govpay', 'password', '');

        $http = $this->makeHttpClient();
        $requestOptions = [
            'headers' => ['Accept' => 'application/json'],
            'query' => $query,
        ];
        if ($username !== '' && $password !== '') {
            $requestOptions['auth'] = [$username, $password];
        }

        $url = rtrim($backofficeUrl, '/') . '/pendenze';
        $resp = $http->request('GET', $url, $requestOptions);
        $json = (string)$resp->getBody();
        $dataArr = json_decode($json, true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($dataArr)) {
            throw new \RuntimeException('Parsing JSON fallito: ' . json_last_error_msg());
        }
        return $dataArr;
    }

    public function showDetail(Request $request, Response $response, array $args): Response
    {
        $this->exposeCurrentUser();

        if (session_status() !== PHP_SESSION_ACTIVE) @session_start();
        $sessionSearch = $_SESSION['pendenze_last_search'] ?? null;

        $idPendenza = $args['idPendenza'] ?? '';
        $queryParams = (array)$request->getQueryParams();
        $returnCandidate = $queryParams['return'] ?? null;

        $allowedReturnPrefixes = ['/pendenze/ricerca', '/pagamenti/ricerca-flussi', '/pagamenti/ricerca-flussi/dettaglio', '/rendicontazione/da-confermare'];
        $sanitizeReturn = static function ($candidate) use ($allowedReturnPrefixes): ?string {
            if (!is_string($candidate) || $candidate === '') {
                return null;
            }
            $decoded = rawurldecode($candidate);
            if ($decoded === '' || $decoded[0] !== '/') {
                return null;
            }
            foreach ($allowedReturnPrefixes as $prefix) {
                if (strncmp($decoded, $prefix, strlen($prefix)) === 0) {
                    return $decoded;
                }
            }
            return null;
        };

        $returnUrl = $sanitizeReturn($returnCandidate);
        if ($returnUrl === null && is_array($sessionSearch) && isset($sessionSearch['return_url'])) {
            $returnUrl = $sanitizeReturn((string)$sessionSearch['return_url']);
        }
        if ($returnUrl === null) {
            $returnUrl = '/pendenze/ricerca';
        }

        $returnOrigin = '';
        if (isset($queryParams['origin']) && is_string($queryParams['origin'])) {
            $returnOrigin = (string)$queryParams['origin'];
        }
        if ($returnOrigin === '' && strncmp($returnUrl, '/pagamenti/ricerca-flussi/dettaglio', strlen('/pagamenti/ricerca-flussi/dettaglio')) === 0) {
            $returnOrigin = 'flusso';
        }

        $highlightParam = isset($queryParams['highlight']) ? (string)$queryParams['highlight'] : '';
        if ($highlightParam === '' && isset($_SESSION['pendenze_last_highlight'])) {
            $highlightParam = (string)$_SESSION['pendenze_last_highlight'];
        }
        if ($highlightParam !== '') {
            $_SESSION['pendenze_last_highlight'] = $highlightParam;
            $mergeQueryParam = static function (string $url, string $key, string $value): string {
                $fragment = '';
                if (($hashPos = strpos($url, '#')) !== false) {
                    $fragment = substr($url, $hashPos);
                    $url = substr($url, 0, $hashPos);
                }
                $parts = parse_url($url);
                $path = $parts['path'] ?? $url;
                $queryData = [];
                if (isset($parts['query'])) {
                    parse_str($parts['query'], $queryData);
                } elseif (($qMarkPos = strpos($url, '?')) !== false) {
                    parse_str(substr($url, $qMarkPos + 1), $queryData);
                }
                $queryData[$key] = $value;
                $queryString = http_build_query($queryData, '', '&', PHP_QUERY_RFC3986);
                return $path . ($queryString !== '' ? ('?' . $queryString) : '') . $fragment;
            };
            $returnUrl = $mergeQueryParam($returnUrl, 'highlight', $highlightParam);
        }

        $cameFromInsert = isset($queryParams['from']) && $queryParams['from'] === 'insert';

        $error = null;
        $pendenza = null;

        $backofficeUrl = SettingsRepository::get('govpay', 'backoffice_url', '');
        $idA2A = (isset($queryParams['idA2A']) && is_string($queryParams['idA2A']) && $queryParams['idA2A'] !== '')
            ? $queryParams['idA2A']
            : SettingsRepository::get('entity', 'id_a2a', '');
        if ($idPendenza === '') {
            $error = 'ID pendenza non specificato';
        } elseif (empty($backofficeUrl)) {
            $error = 'Variabile GOVPAY_BACKOFFICE_URL non impostata';
        } elseif ($idA2A === '') {
            $error = 'Variabile ID_A2A non impostata nel file .env';
        } else {
            try {
                $username = SettingsRepository::get('govpay', 'user', '');
                $password = SettingsRepository::get('govpay', 'password', '');
                $guzzleOptions = [
                    'headers' => ['Accept' => 'application/json'],
                ];
                $authMethod = SettingsRepository::get('govpay', 'authentication_method', '');
                if (in_array(strtolower($authMethod), ['ssl', 'sslheader'], true)) {
                    $cert = SettingsRepository::get('govpay', 'tls_cert_path', '');
                    $key = SettingsRepository::get('govpay', 'tls_key_path', '');
                    $keyPass = SettingsRepository::get('govpay', 'tls_key_password') ?: null;
                    if (!empty($cert) && !empty($key)) {
                        $guzzleOptions['cert'] = $cert;
                        $guzzleOptions['ssl_key'] = $keyPass ? [$key, $keyPass] : $key;
                    } else {
                        $error = 'mTLS abilitato ma GOVPAY_TLS_CERT/GOVPAY_TLS_KEY non impostati';
                    }
                }
                if (!$error && $username !== '' && $password !== '') {
                    $guzzleOptions['auth'] = [$username, $password];
                }

                if (!$error) {
                    $http = $this->makeHttpClient($guzzleOptions);
                    $url = rtrim($backofficeUrl, '/') . '/pendenze/' . rawurlencode((string)$idA2A) . '/' . rawurlencode($idPendenza);
                    $resp = $http->request('GET', $url);
                    $json = (string)$resp->getBody();
                    $data = json_decode($json, true);
                    if (json_last_error() !== JSON_ERROR_NONE) {
                        throw new \RuntimeException('Parsing JSON fallito: ' . json_last_error_msg());
                    }
                    $pendenza = $data;
                }
            } catch (ClientException $ce) {
                $code = $ce->getResponse()->getStatusCode();
                $error = $code === 404 ? 'Pendenza non trovata (404)' : 'Errore client nella chiamata pendenza: ' . $ce->getMessage();
            } catch (\Throwable $e) {
                $error = 'Errore chiamata pendenza: ' . $e->getMessage();
            }
        }

        // Attempt to fetch related pendenze for the same document by searching
        // for pendenze with the same debtor (idDebitore) and the same
        // dataCaricamento day, then filter locally by documento.identificativo.
        $relatedPendenze = [];
        try {
            if (is_array($pendenza) && !empty($pendenza)) {
                $documentId = $pendenza['documento']['identificativo'] ?? $pendenza['documento']['identificativoDocumento'] ?? null;
                // Deriva idDebitore dal soggettoPagatore.identificativo o da idDebitore diretto
                $idDebitore = $pendenza['soggettoPagatore']['identificativo'] ?? $pendenza['idDebitore'] ?? null;
                $dataCar = $pendenza['dataCaricamento'] ?? $pendenza['data_caricamento'] ?? null;
                $backofficeUrl = SettingsRepository::get('govpay', 'backoffice_url', '');
                $idA2A = SettingsRepository::get('entity', 'id_a2a', '');
                if ($documentId && $idDebitore && $dataCar && $backofficeUrl && $idA2A) {
                    // build HTTP client options (reuse existing approach)
                    $username = SettingsRepository::get('govpay', 'user', '');
                    $password = SettingsRepository::get('govpay', 'password', '');
                    $guzzleOptions = ['headers' => ['Accept' => 'application/json']];
                    $authMethod = SettingsRepository::get('govpay', 'authentication_method', '');
                    if (in_array(strtolower($authMethod), ['ssl', 'sslheader'], true)) {
                        $cert = SettingsRepository::get('govpay', 'tls_cert_path', '');
                        $key = SettingsRepository::get('govpay', 'tls_key_path', '');
                        $keyPass = SettingsRepository::get('govpay', 'tls_key_password') ?: null;
                        if (!empty($cert) && !empty($key)) {
                            $guzzleOptions['cert'] = $cert;
                            $guzzleOptions['ssl_key'] = $keyPass ? [$key, $keyPass] : $key;
                        }
                    }
                    if ($username !== '' && $password !== '') {
                        $guzzleOptions['auth'] = [$username, $password];
                    }
                    $http = $this->makeHttpClient($guzzleOptions);

                    // Date range for the same generation day
                    try {
                        $dt = new \DateTime($dataCar);
                        $start = $dt->format('Y-m-d') . 'T00:00:00';
                        $end = $dt->format('Y-m-d') . 'T23:59:59';
                    } catch (\Throwable $_) {
                        $start = null;
                        $end = null;
                    }

                    if ($start !== null && $end !== null) {
                        $page = 1;
                        $perPage = 100;
                        $maxPages = 50; // safety cap to avoid infinite loops
                        while ($page <= $maxPages) {
                            $query = [
                                'idDominio' => $pendenza['idDominio'] ?? (SettingsRepository::get('entity', 'id_dominio', '')),
                                'idA2A' => $idA2A,
                                'idDebitore' => $idDebitore,
                                'dataDa' => $start,
                                'dataA' => $end,
                                'pagina' => $page,
                                'risultatiPerPagina' => $perPage,
                            ];
                            try {
                                $dataArr = $this->callBackofficeFindPendenze($query);
                                $candidates = $dataArr['risultati'] ?? $dataArr['results'] ?? $dataArr;
                                if (is_array($candidates)) {
                                    foreach ($candidates as $cand) {
                                        $candDocId = $cand['documento']['identificativo'] ?? $cand['documento']['identificativoDocumento'] ?? null;
                                        if ($candDocId !== null && (string)$candDocId === (string)$documentId) {
                                            $relatedPendenze[] = $cand;
                                        }
                                    }
                                }
                                // paging heuristics: try to detect last page
                                $numPagine = $dataArr['numPagine'] ?? $dataArr['num_pagine'] ?? ($dataArr['metaDatiPaginazione']['numPagine'] ?? null);
                                if ($numPagine !== null) {
                                    $numPagine = (int)$numPagine;
                                    if ($page >= $numPagine) break;
                                } else {
                                    // if fewer results than page size, likely last page
                                    if (!is_array($candidates) || count($candidates) < $perPage) break;
                                }
                                $page++;
                            } catch (\Throwable $e) {
                                // Log and break: don't fail the whole detail page
                                Logger::getInstance()->warning('Errore ricerca pendenze correlate: ' . $e->getMessage(), ['idDebitore' => $idDebitore, 'documento' => $documentId]);
                                break;
                            }
                        }
                    }
                }
            }
        } catch (\Throwable $_) {
            // swallow: non vogliamo bloccare la visualizzazione del dettaglio
            Logger::getInstance()->warning('Errore building related pendenze: ' . $_->getMessage());
            $relatedPendenze = [];
        }

        // Build a quick lookup of related pendenze keyed by their rata indice (if available)
        $relatedByRata = [];
        if (count($relatedPendenze) > 0) {
            foreach ($relatedPendenze as $rp) {
                $indices = [];
                if (isset($rp['documento']['rata'])) {
                    if (!is_array($rp['documento']['rata'])) {
                        $indices[] = (string)$rp['documento']['rata'];
                    } else {
                        foreach ($rp['documento']['rata'] as $rra) {
                            if (isset($rra['indice'])) $indices[] = (string)$rra['indice'];
                        }
                    }
                }
                if (isset($rp['proprieta']['rate']) && is_array($rp['proprieta']['rate'])) {
                    foreach ($rp['proprieta']['rate'] as $rra) {
                        if (isset($rra['indice'])) $indices[] = (string)$rra['indice'];
                    }
                }
                $indices = array_filter(array_unique($indices), fn($v) => $v !== '');
                foreach ($indices as $i) {
                    $relatedByRata[(string)$i] = $rp;
                }
            }
        }

        // Determine explicitly whether the opened pendenza contains a scalar
        // documento.rata (the only acceptable source for automatic highlighting).
        $currentRate = null;
        $rateInfoSource = 'none';
        if (is_array($pendenza) && !empty($pendenza)) {
            if (isset($pendenza['documento']['rata']) && !is_array($pendenza['documento']['rata'])) {
                $currentRate = (string)$pendenza['documento']['rata'];
                $rateInfoSource = 'documento_rata_scalar';
            } elseif (isset($pendenza['documento']['rata']) && is_array($pendenza['documento']['rata'])) {
                $rateInfoSource = 'documento_rata_array';
            } elseif (isset($pendenza['proprieta']['rate']) && is_array($pendenza['proprieta']['rate'])) {
                $rateInfoSource = 'proprieta_rate';
            } elseif (isset($pendenza['proprieta']['numeroRate'])) {
                $rateInfoSource = 'proprieta_numeroRate';
            }

            // IMPORTANT: do not attempt to infer the current rate from related
            // pendenze. This was a heuristic that produced non-deterministic
            // highlights and hid the real issue (missing scalar value in the
            // primary pendenza). 
        }

        // Fetch tipologie for the template
        $idDominio = $pendenza['idDominio'] ?? (SettingsRepository::get('entity', 'id_dominio', ''));
        $tipologie = [];
        if ($idDominio) {
            try {
                $repo = new EntrateRepository();
                $tipologie = $repo->listAbilitateByDominioForUser($idDominio, (int)($_SESSION['user']['id'] ?? 0), (string)($_SESSION['user']['role'] ?? 'user'));
            } catch (\Throwable $e) {
                // ignore
            }
        }

        $paymentAttempts = $this->normalizePaymentAttempts($pendenza, $idDominio);

        $incassoRows = [];
        try {
            if ($idDominio !== '' && is_array($pendenza)) {
                $iuvForLookup = $pendenza['identificativoUnivocoVersamento'] ?? $pendenza['iuv'] ?? null;
                $repo = new \App\Database\FlussiRendicontazioniRepository();
                $incassoRows = $repo->findByPendenza($idDominio, $idPendenza, $iuvForLookup ?: null);
            }
        } catch (\Throwable $e) {
            Logger::getInstance()->warning('Errore lettura incasso ragioneria: ' . $e->getMessage());
        }

        // Notifiche App IO ed Email di rendicontazione: non possono essere scritte su GovPay
        // (rifiuta PUT su pendenza ESEGUITO, VER_003) — le mostriamo comunque nel
        // timeline "Notifiche" del dettaglio come voci sintetiche lette da
        // flussi_rendicontazioni.rendicontazione_appio_stato e rendicontazione_email_stato,
        // senza toccare i datiAllegati reali della pendenza.
        if (is_array($pendenza) && !empty($pendenza)) {
            foreach ($incassoRows as $incassoRow) {
                if (($incassoRow['rendicontazione_appio_stato'] ?? '') === 'INVIATO') {
                    if (!isset($pendenza['datiAllegati']) || !is_array($pendenza['datiAllegati'])) {
                        $pendenza['datiAllegati'] = [];
                    }
                    if (!isset($pendenza['datiAllegati']['notifiche']) || !is_array($pendenza['datiAllegati']['notifiche'])) {
                        $pendenza['datiAllegati']['notifiche'] = [];
                    }
                    $timestampAppio = (string)(
                        $incassoRow['rendicontazione_appio_inviato_at']
                        ?? $incassoRow['rendicontazione_confermato_at']
                        ?? $incassoRow['data_pagamento']
                        ?? ''
                    );
                    $messageIdAppio = $incassoRow['rendicontazione_appio_message_id'] ?? null;
                    $pendenza['datiAllegati']['notifiche'][] = [
                        'timestamp'    => $timestampAppio !== '' ? $timestampAppio : date('Y-m-d H:i:s'),
                        'tipo'         => 'notifica pagamento registrato',
                        'canale'       => 'app_io',
                        'destinatario' => $messageIdAppio ?? 'N/A',
                        'esito'        => 'OK',
                        'message_id'   => $messageIdAppio,
                        'errore'       => null,
                    ];
                }

                if (($incassoRow['rendicontazione_email_stato'] ?? '') === 'INVIATO') {
                    if (!isset($pendenza['datiAllegati']) || !is_array($pendenza['datiAllegati'])) {
                        $pendenza['datiAllegati'] = [];
                    }
                    if (!isset($pendenza['datiAllegati']['notifiche']) || !is_array($pendenza['datiAllegati']['notifiche'])) {
                        $pendenza['datiAllegati']['notifiche'] = [];
                    }
                    $timestampEmail = (string)(
                        $incassoRow['rendicontazione_email_inviata_at']
                        ?? $incassoRow['rendicontazione_confermato_at']
                        ?? $incassoRow['data_pagamento']
                        ?? ''
                    );
                    $destEmail = (string)(
                        $pendenza['soggettoPagatore']['email']
                        ?? $pendenza['proprieta']['email']
                        ?? $pendenza['proprieta']['emailPagatore']
                        ?? 'N/A'
                    );
                    $pendenza['datiAllegati']['notifiche'][] = [
                        'timestamp'    => $timestampEmail !== '' ? $timestampEmail : date('Y-m-d H:i:s'),
                        'tipo'         => 'notifica pagamento registrato',
                        'canale'       => 'email',
                        'destinatario' => $destEmail,
                        'esito'        => 'OK',
                        'message_id'   => null,
                        'errore'       => null,
                    ];
                }
            }
        }

        return $this->twig->render($response, 'pendenze/dettaglio.html.twig', [
            'idPendenza' => $idPendenza,
            'return_url' => $returnUrl,
            'return_origin' => $returnOrigin,
            'pendenza' => $pendenza,
            'error' => $error,
            'id_dominio' => $idDominio,
            'came_from_insert' => $cameFromInsert,
            'related_pendenze' => $relatedPendenze,
            'related_by_rata' => $relatedByRata,
            'current_rate' => $currentRate,
            'rate_info_source' => $rateInfoSource,
            'payment_attempts' => $paymentAttempts,
            'tipologie' => $tipologie,
            'incasso_rows' => $incassoRows,
        ]);
    }

    public function downloadAvviso(Request $request, Response $response, array $args): Response
    {
        $idDominio    = (string)($args['idDominio'] ?? '');
        $numeroAvviso = (string)($args['numeroAvviso'] ?? '');
        if ($idDominio === '' || $numeroAvviso === '') {
            $response->getBody()->write('Parametri mancanti');
            return $response->withStatus(400);
        }

        try {
            $govResp     = $this->fetchAvvisoPdfResponse($idDominio, $numeroAvviso);
            if ($govResp->getStatusCode() < 200 || $govResp->getStatusCode() >= 300) {
                // 3xx (redirect mai seguiti dalla factory): non e' un PDF, non servirlo come allegato
                $response->getBody()->write('Errore scaricamento avviso: HTTP ' . $govResp->getStatusCode());
                return $response->withStatus(502);
            }
            $contentType = $govResp->getHeaderLine('Content-Type') ?: 'application/pdf';
            $filename    = 'avviso-' . $idDominio . '-' . $numeroAvviso . '.pdf';
            $response    = $response
                ->withHeader('Content-Type', $contentType)
                ->withHeader('Content-Disposition', 'attachment; filename="' . $filename . '"')
                ->withHeader('Cache-Control', 'no-store');
            $response->getBody()->write((string)$govResp->getBody());
            return $response;
        } catch (ClientException $ce) {
            $code = $ce->getResponse()->getStatusCode();
            $msg  = $code === 404 ? 'Avviso non trovato' : ('Errore client avviso: ' . \App\Services\ThrowableSummary::forDisplay($ce));
            $response->getBody()->write($msg);
            return $response->withStatus($code ?: 500);
        } catch (\Throwable $e) {
            $response->getBody()->write('Errore scaricamento avviso: ' . \App\Services\ThrowableSummary::forDisplay($e));
            return $response->withStatus(500);
        }
    }

    /**
     * Scarica il PDF (o lo ritrasmette) che contiene gli avvisi associati a un documento.
     * Supporta query param 'numeriAvviso' come CSV o array, e 'inline' per aprire nel browser.
     */
    public function downloadAvvisiDocumento(Request $request, Response $response, array $args): Response
    {
        $idDominio = SettingsRepository::get('entity', 'id_dominio', '');
        $numeroDocumento = $args['numeroDocumento'] ?? '';
        if ($idDominio === '' || $numeroDocumento === '') {
            $response->getBody()->write('Parametri mancanti');
            return $response->withStatus(400);
        }

        // Gather numeriAvviso from query string or POST body and normalize
        $params = (array)$request->getQueryParams();
        $numeri = [];
        if (!empty($params['numeriAvviso'])) {
            if (is_array($params['numeriAvviso'])) {
                $numeri = array_map('trim', $params['numeriAvviso']);
            } else {
                $numeri = array_filter(array_map('trim', explode(',', (string)$params['numeriAvviso'])));
            }
        }
        if (empty($numeri)) {
            $body = $request->getParsedBody();
            if (is_array($body) && !empty($body['numeriAvviso'])) {
                $numeri = is_array($body['numeriAvviso']) ? $body['numeriAvviso'] : array_filter(array_map('trim', explode(',', (string)$body['numeriAvviso'])));
            }
        }

        $inline = isset($params['inline']) && ($params['inline'] === '1' || $params['inline'] === 'true');

        // Validate numeriAvviso entries if present: must be 18 digits each (pattern from API)
        $invalid = [];
        foreach ($numeri as $n) {
            $s = trim((string)$n);
            if ($s === '') continue; // ignore blanks
            if (!preg_match('/^[0-9]{18}$/', $s)) {
                $invalid[] = $s;
            }
        }
        if (!empty($invalid)) {
            $response->getBody()->write('numeriAvviso non validi: ' . implode(', ', $invalid));
            return $response->withStatus(400);
        }

        // Use Pendenze v2 client for avvisi/documento (no ID_A2A required)
        $pendenzeHost = SettingsRepository::get('govpay', 'pendenze_url', '');
        if (empty($pendenzeHost) || !class_exists('\GovPay\Pendenze\Api\PendenzeApi')) {
            $response->getBody()->write('Client Pendenze v2 non disponibile o GOVPAY_PENDENZE_URL non impostata');
            return $response->withStatus(500);
        }

        try {
            $config = new \GovPay\Pendenze\Configuration();
            $config->setHost(rtrim($pendenzeHost, '/'));
            $username = SettingsRepository::get('govpay', 'user', '');
            $password = SettingsRepository::get('govpay', 'password', '');
            if ($username !== '' && $password !== '') {
                // Some generated clients accept basic auth via Configuration setters
                $config->setUsername($username);
                $config->setPassword($password);
            }
            $guzzleOptions = [];
            $authMethod = SettingsRepository::get('govpay', 'authentication_method', '');
            if (in_array(strtolower($authMethod), ['ssl', 'sslheader'], true)) {
                $cert = SettingsRepository::get('govpay', 'tls_cert_path', '');
                $key = SettingsRepository::get('govpay', 'tls_key_path', '');
                $keyPass = SettingsRepository::get('govpay', 'tls_key_password') ?: null;
                if (!empty($cert) && !empty($key)) {
                    $guzzleOptions['cert'] = $cert;
                    $guzzleOptions['ssl_key'] = $keyPass ? [$key, $keyPass] : $key;
                } else {
                    $response->getBody()->write('mTLS abilitato ma GOVPAY_TLS_CERT/GOVPAY_TLS_KEY non impostati');
                    return $response->withStatus(500);
                }
            }

            // Log parameters for debugging
            \App\Logger::getInstance()->info('downloadAvvisiDocumento: calling Pendenze v2', [
                'idDominio' => $idDominio,
                'numeroDocumento' => $numeroDocumento,
                'numeriAvviso' => $numeri
            ]);

            $httpClient = new Client($guzzleOptions);
            $pApi = new \GovPay\Pendenze\Api\PendenzeApi($httpClient, $config);
            // Pendenze v2 signature: getAvvisiDocumento($id_dominio, $numero_documento, $lingua_secondaria = null, $numeri_avviso = null)
            $result = $pApi->getAvvisiDocumento($idDominio, $numeroDocumento, null, (!empty($numeri) ? $numeri : null));

            if ($result instanceof \SplFileObject) {
                $stream = fopen((string)$result->getRealPath(), 'rb');
                $content = stream_get_contents($stream);
                fclose($stream);
                $disposition = $inline ? 'inline' : 'attachment';
                $filename = 'avvisi-' . $numeroDocumento . '.pdf';
                $response = $response->withHeader('Content-Type', 'application/pdf')
                    ->withHeader('Content-Disposition', $disposition . '; filename="' . $filename . '"')
                    ->withHeader('Cache-Control', 'no-store');
                $response->getBody()->write($content);
                return $response;
            }

            $response->getBody()->write('Risposta inattesa dal Backoffice');
            return $response->withStatus(502);
        } catch (\GovPay\Pendenze\ApiException $e) {
            $code = $e->getCode() ?: 502;
            $body = $e->getResponseBody();
            Logger::getInstance()->error('Errore getAvvisiDocumento (Pendenze v2 client)', ['code' => $code, 'body' => $body, 'exception' => $e->getMessage()]);
            $response->getBody()->write('Errore chiamata Pendenze v2: ' . \App\Services\ThrowableSummary::forDisplay($e));
            return $response->withStatus($code);
        } catch (\Throwable $e) {
            Logger::getInstance()->error('Errore getAvvisiDocumento generico', ['error' => $e->getMessage()]);
            $response->getBody()->write('Errore chiamata Pendenze v2: ' . \App\Services\ThrowableSummary::forDisplay($e));
            return $response->withStatus(502);
        }
    }

    public function downloadRicevuta(Request $request, Response $response, array $args): Response
    {
        $idDominio = (string)($args['idDominio'] ?? '');
        $iuv       = (string)($args['iuv'] ?? '');
        $ccp       = (string)($args['ccp'] ?? '');
        if ($idDominio === '' || $iuv === '' || $ccp === '') {
            $response->getBody()->write('Parametri mancanti');
            return $response->withStatus(400);
        }

        try {
            $govResp     = $this->fetchRicevutaPdfResponse($idDominio, $iuv, $ccp);
            if ($govResp->getStatusCode() < 200 || $govResp->getStatusCode() >= 300) {
                // 3xx (redirect mai seguiti dalla factory): non e' un PDF, non servirlo come allegato
                $response->getBody()->write('Errore scaricamento ricevuta: HTTP ' . $govResp->getStatusCode());
                return $response->withStatus(502);
            }
            $contentType = $govResp->getHeaderLine('Content-Type') ?: 'application/pdf';
            $filename    = 'rt-' . $iuv . '-' . $ccp . '.pdf';
            $response    = $response
                ->withHeader('Content-Type', $contentType)
                ->withHeader('Content-Disposition', 'attachment; filename="' . $filename . '"')
                ->withHeader('Cache-Control', 'no-store');
            $response->getBody()->write((string)$govResp->getBody());
            return $response;
        } catch (ClientException $ce) {
            $code = $ce->getResponse()->getStatusCode();
            $msg  = $code === 404 ? 'Ricevuta non trovata' : ('Errore client ricevuta: ' . \App\Services\ThrowableSummary::forDisplay($ce));
            $response->getBody()->write($msg);
            return $response->withStatus($code ?: 500);
        } catch (\Throwable $e) {
            $response->getBody()->write('Errore scaricamento ricevuta: ' . \App\Services\ThrowableSummary::forDisplay($e));
            return $response->withStatus(500);
        }
    }

    public function downloadDominioLogo(Request $request, Response $response, array $args): Response
    {
        $idDominio = $args['idDominio'] ?? '';
        if ($idDominio === '') {
            $response->getBody()->write('Parametri mancanti');
            return $response->withStatus(400);
        }

        $backofficeUrl = SettingsRepository::get('govpay', 'backoffice_url', '');
        if (empty($backofficeUrl)) {
            $response->getBody()->write('GOVPAY_BACKOFFICE_URL non impostata');
            return $response->withStatus(500);
        }

        $username = SettingsRepository::get('govpay', 'user', '');
        $password = SettingsRepository::get('govpay', 'password', '');
        $guzzleOptions = [
            'headers' => ['Accept' => 'image/avif,image/webp,image/apng,image/svg+xml,image/*;q=0.8,*/*;q=0.5'],
        ];
        $authMethod = SettingsRepository::get('govpay', 'authentication_method', '');
        if (in_array(strtolower($authMethod), ['ssl', 'sslheader'], true)) {
            $cert = SettingsRepository::get('govpay', 'tls_cert_path', '');
            $key = SettingsRepository::get('govpay', 'tls_key_path', '');
            $keyPass = SettingsRepository::get('govpay', 'tls_key_password') ?: null;
            if (!empty($cert) && !empty($key)) {
                $guzzleOptions['cert'] = $cert;
                $guzzleOptions['ssl_key'] = $keyPass ? [$key, $keyPass] : $key;
            } else {
                $response->getBody()->write('mTLS abilitato ma GOVPAY_TLS_CERT/GOVPAY_TLS_KEY non impostati');
                return $response->withStatus(500);
            }
        }
        if ($username !== '' && $password !== '') {
            $guzzleOptions['auth'] = [$username, $password];
        }

        try {
            $http = new Client($guzzleOptions);
            $url = rtrim($backofficeUrl, '/') . '/domini/' . rawurlencode($idDominio) . '/logo';
            $resp = $http->request('GET', $url);
            $contentType = $resp->getHeaderLine('Content-Type') ?: 'image/png';
            $bytes = (string)$resp->getBody();
            $filename = 'logo-' . $idDominio;

            $response = $response
                ->withHeader('Content-Type', $contentType)
                ->withHeader('Content-Disposition', 'inline; filename="' . $filename . '"')
                ->withHeader('Cache-Control', 'no-store');
            $response->getBody()->write($bytes);
            return $response;
        } catch (ClientException $ce) {
            // Continua con fallback
        } catch (\Throwable $e) {
            // Prosegue con fallback
        }

        try {
            if (!class_exists('GovPay\\Backoffice\\Api\\EntiCreditoriApi')) {
                $response->getBody()->write('Client Backoffice EntiCreditori non disponibile');
                return $response->withStatus(500);
            }

            $config = new BackofficeConfiguration();
            $config->setHost(rtrim($backofficeUrl, '/'));
            if ($username !== '' && $password !== '') {
                $config->setUsername($username);
                $config->setPassword($password);
            }

            $httpClient = new Client($guzzleOptions);
            $entiApi = new \GovPay\Backoffice\Api\EntiCreditoriApi($httpClient, $config);
            $domRes = $entiApi->getDominio($idDominio);

            $logo = null;
            if (is_object($domRes)) {
                if (method_exists($domRes, 'getLogo')) {
                    $logo = $domRes->getLogo();
                } elseif (property_exists($domRes, 'logo')) {
                    $logo = $domRes->logo;
                }
            }
            if ($logo === null) {
                $domData = json_decode(json_encode($domRes), true);
                if (is_array($domData)) {
                    $logo = $domData['logo'] ?? null;
                }
            }

            if (!$logo || !is_string($logo)) {
                $response->getBody()->write('Logo non disponibile');
                return $response->withStatus(404);
            }

            if (preg_match('/^data:(image\/[a-zA-Z0-9.+-]+);base64,(.*)$/', $logo, $matches)) {
                $contentType = $matches[1];
                $bytes = base64_decode($matches[2], true);
                if ($bytes === false) {
                    $response->getBody()->write('Logo non valido');
                    return $response->withStatus(415);
                }

                $response = $response
                    ->withHeader('Content-Type', $contentType)
                    ->withHeader('Content-Disposition', 'inline; filename="logo-' . $idDominio . '"')
                    ->withHeader('Cache-Control', 'no-store');
                $response->getBody()->write($bytes);
                return $response;
            }

            $bytes = base64_decode($logo, true);
            if ($bytes !== false && $bytes !== '') {
                $response = $response
                    ->withHeader('Content-Type', 'image/png')
                    ->withHeader('Content-Disposition', 'inline; filename="logo-' . $idDominio . '.png"')
                    ->withHeader('Cache-Control', 'no-store');
                $response->getBody()->write($bytes);
                return $response;
            }

            if (str_starts_with($logo, '/')) {
                try {
                    $http = new Client($guzzleOptions);
                    $url = rtrim($backofficeUrl, '/') . $logo;
                    $resp = $http->request('GET', $url);
                    $contentType = $resp->getHeaderLine('Content-Type') ?: 'image/png';
                    $bytes = (string)$resp->getBody();

                    $response = $response
                        ->withHeader('Content-Type', $contentType)
                        ->withHeader('Content-Disposition', 'inline; filename="logo-' . $idDominio . '"')
                        ->withHeader('Cache-Control', 'no-store');
                    $response->getBody()->write($bytes);
                    return $response;
                } catch (\Throwable $e) {
                    // Continua verso 404
                }
            }

            $response->getBody()->write('Logo non disponibile');
            return $response->withStatus(404);
        } catch (\Throwable $e) {
            $response->getBody()->write('Errore recupero logo: ' . \App\Services\ThrowableSummary::forDisplay($e));
            return $response->withStatus(500);
        }
    }

    private function exposeCurrentUser(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE && isset($_SESSION['user'])) {
            $this->twig->getEnvironment()->addGlobal('current_user', $_SESSION['user']);
        }
    }

    public function showEdit(Request $request, Response $response, array $args): Response
    {
        $this->exposeCurrentUser();

        if (session_status() !== PHP_SESSION_ACTIVE) @session_start();
        $sessionSearch = $_SESSION['pendenze_last_search'] ?? null;

        $idPendenza = $args['idPendenza'] ?? '';
        $queryParams = (array)$request->getQueryParams();
        $returnCandidate = $queryParams['return'] ?? null;
        $returnUrl = null;
        if (is_string($returnCandidate) && $returnCandidate !== '') {
            $returnUrl = $returnCandidate;
        } elseif (is_array($sessionSearch) && isset($sessionSearch['return_url'])) {
            $returnUrl = (string)$sessionSearch['return_url'];
        }
        if (!is_string($returnUrl) || $returnUrl === '' || strpos($returnUrl, '/pendenze/ricerca') !== 0) {
            $returnUrl = '/pendenze/ricerca';
        }

        $error = null;
        $pendenza = null;

        // Recupera i dati della pendenza esistente
        $backofficeUrl = SettingsRepository::get('govpay', 'backoffice_url', '');
        $idA2A = (isset($queryParams['idA2A']) && is_string($queryParams['idA2A']) && $queryParams['idA2A'] !== '')
            ? $queryParams['idA2A']
            : SettingsRepository::get('entity', 'id_a2a', '');
        if ($idPendenza === '') {
            $error = 'ID pendenza non specificato';
        } elseif (empty($backofficeUrl)) {
            $error = 'Variabile GOVPAY_BACKOFFICE_URL non impostata';
        } elseif ($idA2A === '') {
            $error = 'Variabile ID_A2A non impostata nel file .env';
        } else {
            try {
                $username = SettingsRepository::get('govpay', 'user', '');
                $password = SettingsRepository::get('govpay', 'password', '');
                $guzzleOptions = [
                    'headers' => ['Accept' => 'application/json'],
                ];
                $authMethod = SettingsRepository::get('govpay', 'authentication_method', '');
                if (in_array(strtolower($authMethod), ['ssl', 'sslheader'], true)) {
                    $cert = SettingsRepository::get('govpay', 'tls_cert_path', '');
                    $key = SettingsRepository::get('govpay', 'tls_key_path', '');
                    $keyPass = SettingsRepository::get('govpay', 'tls_key_password') ?: null;
                    if (!empty($cert) && !empty($key)) {
                        $guzzleOptions['cert'] = $cert;
                        $guzzleOptions['ssl_key'] = $keyPass ? [$key, $keyPass] : $key;
                    } else {
                        $error = 'mTLS abilitato ma GOVPAY_TLS_CERT/GOVPAY_TLS_KEY non impostati';
                    }
                }
                if (!$error && $username !== '' && $password !== '') {
                    $guzzleOptions['auth'] = [$username, $password];
                }

                if (!$error) {
                    $http = $this->makeHttpClient($guzzleOptions);
                    $url = rtrim($backofficeUrl, '/') . '/pendenze/' . rawurlencode((string)$idA2A) . '/' . rawurlencode($idPendenza);
                    $resp = $http->request('GET', $url);
                    $json = (string)$resp->getBody();
                    $data = json_decode($json, true);
                    if (json_last_error() !== JSON_ERROR_NONE) {
                        throw new \RuntimeException('Parsing JSON fallito: ' . json_last_error_msg());
                    }
                    $pendenza = $data;
                }
            } catch (ClientException $ce) {
                $code = $ce->getResponse()->getStatusCode();
                $error = $code === 404 ? 'Pendenza non trovata (404)' : 'Errore client nella chiamata pendenza: ' . $ce->getMessage();
            } catch (\Throwable $e) {
                $error = 'Errore chiamata pendenza: ' . $e->getMessage();
            }
        }

        // Se ci sono errori o la pendenza non è modificabile, reindirizza al dettaglio
        if ($error || !$pendenza || $pendenza['stato'] !== 'NON_ESEGUITA') {
            return $response->withHeader('Location', '/pendenze/dettaglio/' . rawurlencode($idPendenza) . '?error=' . rawurlencode($error ?: 'Pendenza non modificabile'))->withStatus(302);
        }

        // Recupera tipologie abilitate per il dominio
        $idDominio = SettingsRepository::get('entity', 'id_dominio', '');
        $tipologie = [];
        if ($idDominio) {
            try {
                $repo = new EntrateRepository();
                $tipologie = $repo->listAbilitateByDominioForUser($idDominio, (int)($_SESSION['user']['id'] ?? 0), (string)($_SESSION['user']['role'] ?? 'user'));
            } catch (\Throwable $e) {
                $tipologie = [];
            }
        }

        // Prepara i dati per il form di modifica
        $old = $this->preparePendenzaForForm($pendenza);
        $defaultAnno = (int)date('Y');
        if (isset($old['annoRiferimento']) && is_numeric((string)$old['annoRiferimento'])) {
            $defaultAnno = (int)$old['annoRiferimento'];
        }

        return $this->twig->render($response, 'pendenze/modifica.html.twig', [
            'tipologie_pendenze' => $tipologie,
            'id_dominio' => $idDominio,
            'id_a2a' => $idA2A,
            'old' => $old,
            'idPendenza' => $idPendenza,
            'return_url' => $returnUrl,
            'default_anno' => $defaultAnno,
            'can_change_tipologia' => $this->canChangeTipologiaInEdit(),
        ]);
    }

    public function annullaPendenza(Request $request, Response $response, array $args): Response
    {
        $this->exposeCurrentUser();

        $idPendenza = $args['idPendenza'] ?? '';
        $responseData = ['success' => false, 'error' => ''];

        if ($idPendenza === '') {
            $responseData['error'] = 'ID pendenza non specificato';
        } else {
            try {
                // 1) Prima aggiorna lo storico (PUT)
                // Se facessimo prima il PATCH, il PUT successivo potrebbe resettare lo stato (se il backend lo resetta in assenza di campo stato)
                $histRes = $this->fallbackFullPutUpdate($idPendenza, [], 'Annullamento');
                if (!$histRes['success']) {
                    $_SESSION['flash'][] = ['type' => 'error', 'text' => 'Errore aggiornamento storico: ' . implode('; ', $histRes['errors'] ?? [])];
                    return $response->withHeader('Location', '/pendenze/dettaglio/' . rawurlencode($idPendenza))->withStatus(302);
                }

                // 2) Poi aggiorna lo stato (PATCH)
                $result = $this->updatePendenzaStatus($idPendenza, 'ANNULLATA');
                if ($result['success']) {
                    $_SESSION['flash'][] = ['type' => 'success', 'text' => 'Pendenza annullata con successo'];
                    return $response->withHeader('Location', '/pendenze/dettaglio/' . rawurlencode($idPendenza))->withStatus(302);
                } else {
                    $_SESSION['flash'][] = ['type' => 'error', 'text' => $result['error']];
                    return $response->withHeader('Location', '/pendenze/dettaglio/' . rawurlencode($idPendenza))->withStatus(302);
                }
            } catch (\Throwable $e) {
                $_SESSION['flash'][] = ['type' => 'error', 'text' => 'Errore: ' . $e->getMessage()];
                return $response->withHeader('Location', '/pendenze/dettaglio/' . rawurlencode($idPendenza))->withStatus(302);
            }
        }

        // Fallback error
        $_SESSION['flash'][] = ['type' => 'error', 'text' => $responseData['error']];
        return $response->withHeader('Location', '/pendenze/dettaglio/' . rawurlencode($idPendenza))->withStatus(302);
    }

    public function riattivaPendenza(Request $request, Response $response, array $args): Response
    {
        $this->exposeCurrentUser();

        $idPendenza = $args['idPendenza'] ?? '';
        $responseData = ['success' => false, 'error' => ''];

        if ($idPendenza === '') {
            $responseData['error'] = 'ID pendenza non specificato';
        } else {
            try {
                // 1) Prima aggiorna lo stato (PATCH)
                // Questo sblocca la pendenza dallo stato ANNULLATA a NON_ESEGUITA
                $result = $this->updatePendenzaStatus($idPendenza, 'NON_ESEGUITA');
                
                if ($result['success']) {
                    // 2) Poi aggiorna lo storico (PUT)
                    // Ora la pendenza è NON_ESEGUITA, quindi il PUT (che implica NON_ESEGUITA) è valido.
                    $histRes = $this->fallbackFullPutUpdate($idPendenza, [], 'Riattivazione');
                    
                    // Nota: se il PUT fallisce, la pendenza è comunque riattivata.
                    // Potremmo gestire l'errore ma per ora diamo priorità al successo dell'azione principale.
                    if (!$histRes['success']) {
                        $_SESSION['flash'][] = ['type' => 'warning', 'text' => 'Pendenza riattivata, ma errore aggiornamento storico: ' . implode('; ', $histRes['errors'] ?? [])];
                    } else {
                        $_SESSION['flash'][] = ['type' => 'success', 'text' => 'Pendenza riattivata con successo'];
                    }
                    return $response->withHeader('Location', '/pendenze/dettaglio/' . rawurlencode($idPendenza))->withStatus(302);
                } else {
                    $_SESSION['flash'][] = ['type' => 'error', 'text' => $result['error']];
                    return $response->withHeader('Location', '/pendenze/dettaglio/' . rawurlencode($idPendenza))->withStatus(302);
                }
            } catch (\Throwable $e) {
                $_SESSION['flash'][] = ['type' => 'error', 'text' => 'Errore: ' . $e->getMessage()];
                return $response->withHeader('Location', '/pendenze/dettaglio/' . rawurlencode($idPendenza))->withStatus(302);
            }
        }

        // Fallback error
        $_SESSION['flash'][] = ['type' => 'error', 'text' => $responseData['error']];
        return $response->withHeader('Location', '/pendenze/dettaglio/' . rawurlencode($idPendenza))->withStatus(302);
    }

    public function reinviaNotifica(Request $request, Response $response, array $args): Response
    {
        $this->exposeCurrentUser();
        if (session_status() !== PHP_SESSION_ACTIVE) @session_start();

        $idPendenza = (string)($args['idPendenza'] ?? '');
        $params = (array)($request->getParsedBody() ?? []);
        $canale = strtolower(trim((string)($params['canale'] ?? '')));
        $redirect = '/pendenze/dettaglio/' . rawurlencode($idPendenza);

        if ($idPendenza === '') {
            $_SESSION['flash'][] = ['type' => 'error', 'text' => 'ID pendenza non specificato'];
            return $response->withHeader('Location', '/pendenze/ricerca')->withStatus(302);
        }
        if ($canale !== 'email' && $canale !== 'app_io') {
            $_SESSION['flash'][] = ['type' => 'error', 'text' => 'Canale notifica non valido'];
            return $response->withHeader('Location', $redirect)->withStatus(302);
        }

        $backofficeUrl = SettingsRepository::get('govpay', 'backoffice_url', '');
        $idA2A = SettingsRepository::get('entity', 'id_a2a', '');
        if ($backofficeUrl === '' || $idA2A === '') {
            $_SESSION['flash'][] = ['type' => 'error', 'text' => 'Configurazione GovPay incompleta'];
            return $response->withHeader('Location', $redirect)->withStatus(302);
        }

        try {
            $pendenza = $this->fetchPendenzaById($idPendenza);
            if (!is_array($pendenza)) {
                throw new \RuntimeException('Risposta pendenza non valida');
            }

            if ($this->isPendenzaPagata((string)($pendenza['stato'] ?? ''))) {
                $_SESSION['flash'][] = ['type' => 'warning', 'text' => 'Reinvio non consentito: pendenza gia pagata'];
                return $response->withHeader('Location', $redirect)->withStatus(302);
            }

            [$iuvFromResponse, $numeroAvvisoFromResponse] = $this->extractIuvAndNumeroAvviso($pendenza);
            if ($this->isBolloTipo($this->extractIdTipoFromPendenza($pendenza))) {
                $_SESSION['flash'][] = ['type' => 'warning', 'text' => 'Marca da bollo: avviso non pagabile presso PSP, nessuna notifica da reinviare.'];
                return $response->withHeader('Location', $redirect)->withStatus(302);
            }
            $idDominio = (string)($pendenza['idDominio'] ?? (SettingsRepository::get('entity', 'id_dominio', '')));
            $causale = trim((string)($pendenza['causale'] ?? 'Pendenza PagoPA'));
            $importo = (float)($pendenza['importo'] ?? 0.0);
            $frontofficeUrl = $this->resolveFrontofficePublicBaseUrl($request);
            $identificativo = trim((string)($pendenza['soggettoPagatore']['identificativo'] ?? ''));

            $signedPdfUrl = $this->buildPdfDownloadUrl(
                $frontofficeUrl,
                $idDominio,
                $identificativo,
                $iuvFromResponse,
                $numeroAvvisoFromResponse
            );

            $paymentUrl = $this->buildCheckoutStartUrl(
                $frontofficeUrl,
                $identificativo,
                $iuvFromResponse,
                $numeroAvvisoFromResponse
            );

            if ($canale === 'email') {
                $email = trim((string)($pendenza['soggettoPagatore']['email'] ?? ''));
                if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    $_SESSION['flash'][] = ['type' => 'warning', 'text' => 'Reinvio email non possibile: destinatario non valido'];
                    return $response->withHeader('Location', $redirect)->withStatus(302);
                }

                $anagrafica = trim((string)($pendenza['soggettoPagatore']['anagrafica'] ?? ''));
                $pendenzaDataForEmail = [
                    'causale' => $causale,
                    'importo' => $importo,
                    'iuv' => $iuvFromResponse,
                    'numeroAvviso' => $numeroAvvisoFromResponse,
                    'dataScadenza' => (string)($pendenza['dataScadenza'] ?? ''),
                ];

                $mailer = \App\Services\MailerService::forSuite('backoffice');
                $appName = (string)(SettingsRepository::get('entity', 'name', 'GIL'));
                $notificationResult = $mailer->sendPendenzaCreatedNotification(
                    $email,
                    $anagrafica,
                    $pendenzaDataForEmail,
                    $appName,
                    $signedPdfUrl,
                    $paymentUrl,
                    $this->resolveEmbeddedLogoPath()
                );

                if (($notificationResult['esito'] ?? 'ERRORE') === 'OK') {
                    $this->addNotificationToPendenza($idPendenza, $notificationResult, 'Reinvio notifica Email');
                    $_SESSION['flash'][] = ['type' => 'success', 'text' => 'Email reinviata con successo'];
                } else {
                    $failed = [
                        'timestamp' => date('Y-m-d H:i:s'),
                        'esito' => 'ERRORE',
                        'canale' => 'email',
                        'destinatario' => $email,
                        'errore' => (string)($notificationResult['errore'] ?? 'errore sconosciuto'),
                    ];
                    $this->addNotificationToPendenza($idPendenza, $failed, 'Tentativo reinvio notifica Email fallito');
                    $_SESSION['flash'][] = ['type' => 'warning', 'text' => 'Reinvio email fallito: ' . ($notificationResult['errore'] ?? 'errore sconosciuto')];
                }

                return $response->withHeader('Location', $redirect)->withStatus(302);
            }

            $sogTipo = strtoupper(trim((string)($pendenza['soggettoPagatore']['tipo'] ?? 'F')));
            if ($identificativo === '' || $sogTipo !== 'F') {
                $_SESSION['flash'][] = ['type' => 'warning', 'text' => 'Reinvio App IO non possibile: soggetto non compatibile'];
                return $response->withHeader('Location', $redirect)->withStatus(302);
            }

            $idTipo = $this->extractIdTipoFromPendenza($pendenza);
            $ioRepo = new \App\Database\IoServiceRepository();
            $ioService = $ioRepo->getTipologiaService($idTipo) ?? $ioRepo->findDefault();
            if (!$ioService || empty($ioService['api_key_primaria'])) {
                $_SESSION['flash'][] = ['type' => 'warning', 'text' => 'Reinvio App IO non possibile: servizio non configurato'];
                return $response->withHeader('Location', $redirect)->withStatus(302);
            }

            $markdown = "## Pendenza PagoPA\n\n";
            $markdown .= "**Causale**: " . $causale . "\n\n";
            $markdown .= "**Importo**: € " . number_format($importo, 2, ',', '.') . "\n\n";
            if ($iuvFromResponse !== '') {
                $markdown .= "**IUV**: " . $iuvFromResponse . "\n\n";
            }
            $dataScadenza = (string)($pendenza['dataScadenza'] ?? '');
            if ($dataScadenza !== '') {
                $markdown .= "**Scadenza**: " . $dataScadenza . "\n\n";
            }
            if ($signedPdfUrl !== '') {
                $markdown .= "[Scarica il PDF dell'avviso](" . $signedPdfUrl . ")\n\n";
            }
            // Rimosso link "Paga ora" testuale: il tasto ufficiale è nel paymentData (fix 5)

            $paymentData = null;
            // Reinvio App IO: usa prioritariamente il numero avviso per valorizzare payment_data.
            $noticeNum = preg_replace('/\D/', '', $numeroAvvisoFromResponse !== '' ? $numeroAvvisoFromResponse : $iuvFromResponse);
            if (strlen($noticeNum) === 18) {
                $paymentData = [
                    'noticeNumber' => $noticeNum,
                    'amount' => (int)round($importo * 100),
                    'invalidAfterDueDate' => $dataScadenza !== '',
                ];
            }

            $dueDate = $dataScadenza !== '' ? $dataScadenza : null;
            if ($dueDate !== null && strlen($dueDate) === 10) {
                $dueDate .= 'T00:00:00Z';
            }

            $ioSvc = new \App\Services\AppIoService();
            $ioSubject = 'Pendenza PagoPA - ' . substr($causale, 0, 100);
            $result = $ioSvc->sendMessage(
                (string)$ioService['api_key_primaria'],
                $identificativo,
                $ioSubject,
                $markdown,
                $dueDate,
                $paymentData
            );

            if (($result['esito'] ?? 'KO') === 'OK') {
                $ioNotification = [
                    'timestamp' => date('Y-m-d H:i:s'),
                    'esito' => 'OK',
                    'canale' => 'app_io',
                    'destinatario' => $result['id'] ?? 'N/A',
                    'message_id' => $result['id'] ?? null,
                ];
                $this->addNotificationToPendenza($idPendenza, $ioNotification, 'Reinvio notifica App IO');
                $_SESSION['flash'][] = ['type' => 'success', 'text' => 'Messaggio App IO reinviato con successo'];
            } else {
                $ioNotification = [
                    'timestamp' => date('Y-m-d H:i:s'),
                    'esito' => 'ERRORE',
                    'canale' => 'app_io',
                    'destinatario' => $result['id'] ?? 'N/A',
                    'message_id' => $result['id'] ?? null,
                    'errore' => (string)($result['errore'] ?? 'errore sconosciuto'),
                ];
                $this->addNotificationToPendenza($idPendenza, $ioNotification, 'Tentativo reinvio notifica App IO fallito');
                $_SESSION['flash'][] = ['type' => 'warning', 'text' => 'Reinvio App IO fallito: ' . ($result['errore'] ?? 'errore sconosciuto')];
            }

            return $response->withHeader('Location', $redirect)->withStatus(302);
        } catch (\Throwable $e) {
            Logger::getInstance()->error('Errore reinvio notifica', [
                'idPendenza' => $idPendenza,
                'canale' => $canale,
                'error' => $e->getMessage(),
            ]);
            $_SESSION['flash'][] = ['type' => 'error', 'text' => 'Impossibile reinviare la notifica: ' . $e->getMessage()];
            return $response->withHeader('Location', $redirect)->withStatus(302);
        }
    }

    public static function getCurrentOperatorString(): string
    {
        $user = $_SESSION['user'] ?? null;
        if (!is_array($user)) {
            return 'backoffice';
        }
        $parts = [];
        if (!empty($user['last_name'])) $parts[] = $user['last_name'];
        if (!empty($user['first_name'])) $parts[] = $user['first_name'];
        $fullName = implode(' ', $parts);
        $email = $user['email'] ?? '';
        
        if ($fullName !== '' && $email !== '') {
            return $fullName . ' - ' . $email;
        }
        if ($email !== '') {
            return $email;
        }
        if ($fullName !== '') {
            return $fullName;
        }
        return 'backoffice';
    }

    private function isPendenzaPagata(string $stato): bool
    {
        $normalized = strtoupper(trim($stato));
        return in_array($normalized, [
            'ESEGUITA',
            'ESEGUITO',
            'RISCOSSA',
            'INCASSATA',
            'INCASSATO',
            'RENDICONTATA',
            'RENDICONTATO',
        ], true);
    }

    private function canChangeTipologiaInEdit(): bool
    {
        $role = (string)($_SESSION['user']['role'] ?? '');
        return in_array($role, ['admin', 'superadmin'], true);
    }

    public function aggiornaPendenza(Request $request, Response $response, array $args): Response
    {
        $this->exposeCurrentUser();

        $idPendenza = $args['idPendenza'] ?? '';
        $params = (array)($request->getParsedBody() ?? []);
        $canChangeTipologia = $this->canChangeTipologiaInEdit();
        if (!$canChangeTipologia) {
            unset($params['idTipoPendenza']);
        }

        if ($idPendenza === '') {
            return $this->twig->render($response, 'pendenze/modifica.html.twig', [
                'errors' => ['ID pendenza non specificato'],
                'old' => $params,
                'idPendenza' => $idPendenza,
                'return_url' => $params['return_url'] ?? '/pendenze/ricerca',
                'can_change_tipologia' => $canChangeTipologia,
            ]);
        }

        // Validazione e costruzione payload simile al metodo create
        $errors = [];
        $warnings = [];

        // Validazioni di base (causale, importo, ecc.)
        $causale = trim((string)($params['causale'] ?? ''));
        if ($causale === '') {
            $errors[] = 'Causale obbligatoria';
        }

        $importoRaw = $params['importo'] ?? '';
        if ($importoRaw === '' || !is_numeric(str_replace(',', '.', (string)$importoRaw))) {
            $errors[] = 'Importo non valido';
        }
        $importo = (float)str_replace(',', '.', (string)$importoRaw);

        // Se ci sono errori, ricarica il form
        if ($errors) {
            $idDominio = SettingsRepository::get('entity', 'id_dominio', '');
            $tipologie = [];
            if ($idDominio) {
                try {
                    $repo = new EntrateRepository();
                    $tipologie = $repo->listAbilitateByDominioForUser($idDominio, (int)($_SESSION['user']['id'] ?? 0), (string)($_SESSION['user']['role'] ?? 'user'));
                } catch (\Throwable $e) {}
            }
            $defaultAnno = (int)date('Y');
            if (isset($params['annoRiferimento']) && is_numeric((string)$params['annoRiferimento'])) {
                $defaultAnno = (int)$params['annoRiferimento'];
            }

            return $this->twig->render($response, 'pendenze/modifica.html.twig', [
                'errors' => $errors,
                'old' => $params,
                'tipologie_pendenze' => $tipologie,
                'id_dominio' => $idDominio,
                'id_a2a' => SettingsRepository::get('entity', 'id_a2a', ''),
                'idPendenza' => $idPendenza,
                'return_url' => $params['return_url'] ?? '/pendenze/ricerca',
                'default_anno' => $defaultAnno,
                'can_change_tipologia' => $canChangeTipologia,
            ]);
        }

        // Aggiorna direttamente via PUT completo
        \App\Logger::getInstance()->debug('Aggiorna pendenza via PUT diretto');
        $putResult = $this->fallbackFullPutUpdate($idPendenza, $params);
        if ($putResult['success']) {
            if (!empty($putResult['warnings']) && is_array($putResult['warnings'])) {
                foreach ($putResult['warnings'] as $warn) {
                    $_SESSION['flash'][] = ['type' => 'warning', 'text' => (string)$warn];
                }
            }
            $_SESSION['flash'][] = ['type' => 'success', 'text' => 'Pendenza aggiornata con successo'];
            // Sempre torna al dettaglio della pendenza aggiornata, indipendentemente dal return_url
            $redirectUrl = '/pendenze/dettaglio/' . rawurlencode($idPendenza);
            return $response->withHeader('Location', $redirectUrl)->withStatus(302);
        } else {
            $errors[] = 'Errore nell\'aggiornamento della pendenza (PUT): ' . \App\Logger::sanitizeErrorForDisplay(implode('; ', $putResult['errors'] ?? []));
        }

        // In caso di errore, ricarica il form
        $idDominio = SettingsRepository::get('entity', 'id_dominio', '');
        $tipologie = [];
        if ($idDominio) {
            try {
                $repo = new EntrateRepository();
                $tipologie = $repo->listAbilitateByDominio($idDominio);
            } catch (\Throwable $e) {}
        }
        $defaultAnno = (int)date('Y');
        if (isset($params['annoRiferimento']) && is_numeric((string)$params['annoRiferimento'])) {
            $defaultAnno = (int)$params['annoRiferimento'];
        }

        return $this->twig->render($response, 'pendenze/modifica.html.twig', [
            'errors' => $errors,
            'old' => $params,
            'tipologie_pendenze' => $tipologie,
            'id_dominio' => $idDominio,
            'id_a2a' => SettingsRepository::get('entity', 'id_a2a', ''),
            'idPendenza' => $idPendenza,
            'return_url' => $params['return_url'] ?? '/pendenze/ricerca',
            'default_anno' => $defaultAnno,
            'can_change_tipologia' => $canChangeTipologia,
        ]);
    }

    /**
     * Fallback: recupera la pendenza corrente, fonde i campi modificati dal form e invia un PUT completo.
     */
    public function fallbackFullPutUpdate(string $idPendenza, array $params, string $operationName = 'Modifica'): array
    {
        $backofficeUrl = SettingsRepository::get('govpay', 'backoffice_url', '');
        $idA2A = SettingsRepository::get('entity', 'id_a2a', '');
        $errors = [];
        if ($backofficeUrl === '' || $idA2A === '') {
            return ['success' => false, 'errors' => ['Configurazione GovPay incompleta']];
        }

        try {
            // 1) GET pendenza corrente
            $http = $this->makeHttpClient();
            $getUrl = rtrim($backofficeUrl, '/') . '/pendenze/' . rawurlencode((string)$idA2A) . '/' . rawurlencode($idPendenza);
            $resp = $http->request('GET', $getUrl, [ 'headers' => ['Accept' => 'application/json'] ]);
            $cur = json_decode((string)$resp->getBody(), true);
            if (!is_array($cur)) {
                return ['success' => false, 'errors' => ['Risposta GET pendenza non valida']];
            }

            // 2) Filtra solo i campi accettati da PendenzaPut (per evitare UnrecognizedPropertyException)
            $allowedKeys = [
                'numeroAvviso','tassonomia','dataValidita','datiAllegati','tassonomiaAvviso','importo','dataScadenza',
                'dataPromemoriaScadenza','idUnitaOperativa','idDominio','allegati','dataCaricamento','annoRiferimento',
                'divisione','nome','causale','soggettoPagatore','dataNotificaAvviso','cartellaPagamento','documento',
                'proprieta','direzione','idTipoPendenza','voci'
            ];
            $put = array_intersect_key($cur, array_flip($allowedKeys));

            // 3) Merge: applica modifiche dal form
            if (isset($params['causale'])) {
                $put['causale'] = trim((string)$params['causale']);
            }
            if (isset($params['importo'])) {
                $put['importo'] = (float)str_replace(',', '.', (string)$params['importo']);
            }
            if (!empty($params['dataValidita'])) {
                $put['dataValidita'] = $params['dataValidita'];
            } else {
                unset($put['dataValidita']);
            }
            if (!empty($params['dataScadenza'])) {
                $put['dataScadenza'] = $params['dataScadenza'];
            } else {
                unset($put['dataScadenza']);
            }
            if (array_key_exists('annoRiferimento', $params)) {
                $yearRaw = trim((string)$params['annoRiferimento']);
                if ($yearRaw !== '' && is_numeric($yearRaw)) {
                    $put['annoRiferimento'] = (int)$yearRaw;
                }
            }

            // idTipoPendenza: usa quello del form se presente, altrimenti preserva quello attuale
            $idTipoFromForm = trim((string)($params['idTipoPendenza'] ?? ''));
            $idTipoFromCur = $this->extractIdTipoFromPendenza($cur);
            $idTipoEffective = $idTipoFromForm !== '' ? $idTipoFromForm : $idTipoFromCur;
            if ($idTipoEffective !== '') {
                $put['idTipoPendenza'] = $idTipoEffective;
            }

            if (!empty($params['soggettoPagatore']) && is_array($params['soggettoPagatore'])) {
                $s = $params['soggettoPagatore'];
                $tipo = strtoupper((string)($s['tipo'] ?? 'F'));
                $anag = trim((string)($s['anagrafica'] ?? ''));
                $nome = trim((string)($s['nome'] ?? ''));
                $ident = trim((string)($s['identificativo'] ?? ''));
                $email = trim((string)($s['email'] ?? ''));
                $normalized = [ 'tipo' => $tipo, 'identificativo' => $ident ];
                $normalized['anagrafica'] = $tipo === 'F' ? trim(($nome !== '' ? $nome . ' ' : '') . $anag) : $anag;
                if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) $normalized['email'] = $email;
                $put['soggettoPagatore'] = $normalized;
            }

            // 3b) Ricostruisce le voci SOLO SE necessario (se parametri voci o importo sono cambiati)
            // Se non ci sono modifiche a voci/importo, manteniamo le voci originali per evitare di alterare campi immutabili (es. tipoTributo)
            // che buildVociWithAccounting potrebbe sovrascrivere con i default.
            $shouldRebuildVoci = (isset($params['voci']) && is_array($params['voci'])) || 
                                 isset($params['importo']) || 
                                 isset($params['causale']); // La causale potrebbe riflettersi sulla descrizione

            if ($shouldRebuildVoci) {
                $baseVoci = [];
                $existingNormalizedVoci = [];
                if (!empty($cur['voci']) && is_array($cur['voci'])) {
                    $existingNormalizedVoci = $this->normalizeVociInput($cur['voci'], (string)($put['causale'] ?? ''), (float)($put['importo'] ?? 0.0));
                }

                if (!empty($params['voci']) && is_array($params['voci'])) {
                    $baseVoci = $this->normalizeVociInput($params['voci'], (string)($put['causale'] ?? ''), (float)($put['importo'] ?? 0.0));
                }

                if (!empty($baseVoci) && !empty($existingNormalizedVoci)) {
                    $submittedIds = array_values(array_filter(
                        array_map(static fn(array $voce) => (string)($voce['idVocePendenza'] ?? ''), $baseVoci),
                        static fn(string $id) => $id !== ''
                    ));

                    $preservedIds = [];
                    foreach ($existingNormalizedVoci as $existingVoce) {
                        $existingId = (string)($existingVoce['idVocePendenza'] ?? '');
                        if ($existingId !== '' && in_array($existingId, $submittedIds, true)) {
                            continue;
                        }
                        if ($existingId !== '') {
                            $preservedIds[] = $existingId;
                        }
                        $baseVoci[] = $existingVoce;
                    }

                    if (!empty($preservedIds)) {
                        $warnings[] = 'Le voci esistenti non modificate sono state mantenute automaticamente (' . implode(', ', $preservedIds) . ').';
                    }
                } elseif (empty($baseVoci) && !empty($existingNormalizedVoci)) {
                    $baseVoci = $existingNormalizedVoci;
                }

                if (empty($baseVoci)) {
                    $baseVoci[] = [
                        'idVocePendenza' => '1',
                        'descrizione' => (string)($put['causale'] ?? ''),
                        'importo' => (float)($put['importo'] ?? 0.0),
                    ];
                }

                $accountingParams = $params;
                if (!isset($accountingParams['idDominio'])) {
                    $accountingParams['idDominio'] = $put['idDominio'] ?? ($cur['idDominio'] ?? (SettingsRepository::get('entity', 'id_dominio', '')));
                }
                if (!isset($accountingParams['idTipoPendenza']) && $idTipoEffective !== '') {
                    $accountingParams['idTipoPendenza'] = $idTipoEffective;
                }

                $put['voci'] = $this->buildVociWithAccounting($baseVoci, $accountingParams, $cur, $errors, $warnings);
            }
            // else: $put['voci'] rimane quello copiato da $cur all'inizio (array_intersect_key)

            // Aggiungi storico modifiche
            $put['datiAllegati'] = $put['datiAllegati'] ?? [];
            if (!isset($put['datiAllegati']['storico']) || !is_array($put['datiAllegati']['storico'])) {
                $put['datiAllegati']['storico'] = [];
            }
            $put['datiAllegati']['storico'][] = [
                'data' => date('Y-m-d H:i:s'),
                'operatore' => $this->getCurrentOperatorString(),
                'operazione' => $operationName,
            ];

            if ($errors) {
                return ['success' => false, 'errors' => $errors];
            }

            // 4) Non inviare idPendenza/idA2A nel body (sono nell'URL)
            // @phpstan-ignore-next-line unset.offset (idPendenza/idA2A non sono in $allowedKeys quindi $put non li contiene mai per costruzione: unset difensivo, no-op voluto a protezione di futuri cambi ad $allowedKeys)
            unset($put['idPendenza'], $put['idA2A']);
            // Assicura idDominio popolato: obbligatorio per PendenzaPut
            if (empty($put['idDominio'])) {
                $envDom = SettingsRepository::get('entity', 'id_dominio', '');
                if ($envDom !== '') {
                    $put['idDominio'] = $envDom;
                }
            }

            // 5) Invia PUT completo utilizzando l'helper esistente
            $res = $this->sendPendenzaToBackoffice($put, $idPendenza);
            if (!empty($warnings)) {
                $res['warnings'] = array_merge($res['warnings'] ?? [], $warnings);
            }
            return $res;
        } catch (\Throwable $e) {
            $errors[] = $e->getMessage();
            return ['success' => false, 'errors' => $errors];
        }
    }

    public function updatePendenzaStatus(string $idPendenza, string $newStatus): array
    {
        $patchUrl = SettingsRepository::get('govpay', 'pendenze_patch_url', '') ?: SettingsRepository::get('govpay', 'backoffice_url', '');
        $idA2A = SettingsRepository::get('entity', 'id_a2a', '');

        if (empty($patchUrl) || $idA2A === '') {
            return ['success' => false, 'error' => 'Configurazione GovPay incompleta (URL PATCH o ID_A2A mancanti)'];
        }

        try {
            $http = $this->makeHttpClient();
            $url = rtrim($patchUrl, '/') . '/pendenze/' . rawurlencode((string)$idA2A) . '/' . rawurlencode($idPendenza);

            // JSON Patch per aggiornare solo lo stato, come da documentazione e codice di esempio
            $payload = [
                [
                    'op'    => 'REPLACE',
                    'path'  => '/stato',
                    'value' => $newStatus
                ]
            ];

            $reqBody = json_encode($payload);

            \App\Logger::getInstance()->debug('PATCH status request preparing', [
                'url' => $url,
                'method' => 'PATCH',
                'body' => $reqBody
            ]);

            try {
                $resp = $http->patch($url, [
                    'headers' => [
                        'Content-Type' => 'application/json',
                        'Accept' => '*/*'
                    ],
                    'body' => $reqBody,
                    'timeout' => 30,
                    'connect_timeout' => 10,
                    'http_errors' => false
                ]);

                $respBody = (string)$resp->getBody();
                \App\Logger::getInstance()->debug('PATCH status response received', [
                    'status' => $resp->getStatusCode(),
                    'body' => $respBody
                ]);

                if ($resp->getStatusCode() === 200) {
                    return ['success' => true];
                } else {
                    return ['success' => false, 'error' => 'Errore nell\'aggiornamento dello stato: HTTP ' . $resp->getStatusCode() . ' - ' . $respBody];
                }
            } catch (RequestException $e) {
                $resp = $e instanceof ResponseException ? $e->getResponse() : null;
                $respBody = $resp ? (string)$resp->getBody() : null;
                $respStatus = $resp ? $resp->getStatusCode() : null;
                \App\Logger::getInstance()->error('PATCH status request failed (RequestException)', [
                    'message' => $e->getMessage(),
                    'status' => $respStatus,
                    'response_body' => $respBody,
                    'url' => $url,
                    'body' => $reqBody
                ]);
                $errorMsg = $respBody ? \App\Logger::sanitizeErrorForDisplay($respBody) : $e->getMessage();
                return ['success' => false, 'error' => 'Errore chiamata GovPay: HTTP ' . ($respStatus ?? 'N/A') . ' - ' . $errorMsg];
            } catch (\Throwable $e) {
                \App\Logger::getInstance()->error('PATCH status request failed (Throwable)', [
                    'message' => $e->getMessage(),
                    'trace' => $e->getTraceAsString(),
                    'url' => $url,
                    'body' => $reqBody
                ]);
                return ['success' => false, 'error' => 'Errore chiamata GovPay: ' . $e->getMessage()];
            }
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => 'Errore chiamata GovPay: ' . $e->getMessage()];
        }
    }

    private function preparePendenzaForForm(array $pendenza): array
    {
        // Converte i dati della pendenza nel formato atteso dal form
        // idTipoPendenza può essere presente in strutture diverse: tipo.idTipoPendenza, tipoPendenza.idTipoPendenza, idTipoPendenza diretto, oppure nella prima voce come codiceEntrata
        $idTipo = '';
        if (isset($pendenza['tipo']['idTipoPendenza'])) {
            $idTipo = (string)$pendenza['tipo']['idTipoPendenza'];
        } elseif (isset($pendenza['tipoPendenza']['idTipoPendenza'])) {
            $idTipo = (string)$pendenza['tipoPendenza']['idTipoPendenza'];
        } elseif (isset($pendenza['idTipoPendenza'])) {
            $idTipo = (string)$pendenza['idTipoPendenza'];
        }

        $voci = $pendenza['voci'] ?? [];
        $causale = $pendenza['causale'] ?? '';
        if ($causale === '' && is_array($voci) && isset($voci[0]['descrizione'])) {
            // Fallback: usa la descrizione della prima voce come causale se la pendenza non ha causale diretta
            $causale = (string)$voci[0]['descrizione'];
        }

        $soggettoPagatore = $pendenza['soggettoPagatore'] ?? [];
        if (is_array($soggettoPagatore)) {
            $tipoSoggetto = strtoupper((string)($soggettoPagatore['tipo'] ?? 'F'));
            if ($tipoSoggetto === 'F') {
                $fullAnagrafica = trim((string)($soggettoPagatore['anagrafica'] ?? ''));
                $hasNome = isset($soggettoPagatore['nome']) && trim((string)$soggettoPagatore['nome']) !== '';
                if ($fullAnagrafica !== '') {
                    $codiceFiscale = isset($soggettoPagatore['identificativo']) ? (string)$soggettoPagatore['identificativo'] : null;
                    [$nomeStimato, $cognomeStimato] = $this->splitPersonaFisicaAnagrafica($fullAnagrafica, $codiceFiscale);
                    if (!$hasNome && $nomeStimato !== '') {
                        $soggettoPagatore['nome'] = $nomeStimato;
                    }
                    if ($cognomeStimato !== '') {
                        $soggettoPagatore['anagrafica'] = $cognomeStimato;
                    }
                }
            }
        } else {
            $soggettoPagatore = [];
        }

        $form = [
            'idTipoPendenza' => $idTipo,
            'causale' => $causale,
            'importo' => $pendenza['importo'] ?? '',
            'annoRiferimento' => $pendenza['annoRiferimento'] ?? '',
            'soggettoPagatore' => $soggettoPagatore,
            'voci' => $voci,
            'dataValidita' => $pendenza['dataValidita'] ?? '',
            'dataScadenza' => $pendenza['dataScadenza'] ?? '',
            'direzione' => $pendenza['direzione'] ?? '',
            'divisione' => $pendenza['divisione'] ?? '',
            'cartellaPagamento' => $pendenza['cartellaPagamento'] ?? '',
        ];

        $accountingDefaults = $this->extractAccountingDefaultsFromPendenza($pendenza);
        if ($accountingDefaults) {
            $form['ibanAccredito'] = $accountingDefaults['ibanAccredito'] ?? '';
            $form['codiceContabilita'] = $accountingDefaults['codiceContabilita'] ?? ($accountingDefaults['codEntrata'] ?? '');
            $form['tipoBollo'] = $accountingDefaults['tipoBollo'] ?? '';
            $form['tipoContabilita'] = $accountingDefaults['tipoContabilita'] ?? '';
        }

        if (empty($form['idTipoPendenza'])) {
            \App\Logger::getInstance()->debug('preparePendenzaForForm: idTipoPendenza non trovato nelle chiavi standard', [
                'keys' => array_keys($pendenza),
            ]);
        }

        return $form;
    }

    /**
     * Estrae IUV e numero avviso dalla risposta GovPay, provando piu' chiavi/percorsi possibili.
     *
     * @param array $response Risposta GovPay (creazione/lettura pendenza)
     * @return array{0: string, 1: string} Coppia [iuv, numeroAvviso], stringa vuota se non trovato
     */
    public function extractIuvAndNumeroAvviso(array $response): array
    {
        $iuv = '';
        $numeroAvviso = '';

        $iuvPaths = [
            ['iuvPagamento'],
            ['iuv'],
            ['iuvAvviso'],
            ['identificativoUnivocoVersamento'],
            ['numeroAvviso'],
            ['numero_avviso'],
            ['noticeNumber'],
            ['notice_number'],
            ['iuv_pagamento'],
            ['pendenza', 'iuvPagamento'],
            ['pendenza', 'iuv'],
            ['pendenza', 'iuvAvviso'],
            ['pendenza', 'identificativoUnivocoVersamento'],
            ['pendenza', 'numeroAvviso'],
            ['pendenza', 'numero_avviso'],
            ['pendenza', 'noticeNumber'],
            ['pendenza', 'notice_number'],
            ['avvisi', 0, 'iuv'],
            ['avvisi', 0, 'iuvPagamento'],
            ['avvisi', 0, 'iuvAvviso'],
            ['avvisi', 0, 'identificativoUnivocoVersamento'],
            ['avvisi', 0, 'numeroAvviso'],
            ['avvisi', 0, 'numero_avviso'],
            ['avvisi', 0, 'noticeNumber'],
            ['avvisi', 0, 'notice_number'],
            ['rpt', 'datiVersamento', 'identificativoUnivocoVersamento'],
            ['rt', 'datiPagamento', 'identificativoUnivocoVersamento'],
        ];
        foreach ($iuvPaths as $path) {
            $value = $this->extractStringByPath($response, $path);
            if ($value !== '') {
                $iuv = $value;
                break;
            }
        }

        $numeroPaths = [
            ['numeroAvviso'],
            ['numero_avviso'],
            ['iuvAvviso'],
            ['iuv_avviso'],
            ['noticeNumber'],
            ['notice_number'],
            ['pendenza', 'numeroAvviso'],
            ['pendenza', 'numero_avviso'],
            ['pendenza', 'iuvAvviso'],
            ['pendenza', 'iuv_avviso'],
            ['pendenza', 'noticeNumber'],
            ['pendenza', 'notice_number'],
            ['avvisi', 0, 'numeroAvviso'],
            ['avvisi', 0, 'numero_avviso'],
            ['avvisi', 0, 'iuvAvviso'],
            ['avvisi', 0, 'iuv_avviso'],
            ['avvisi', 0, 'noticeNumber'],
            ['avvisi', 0, 'notice_number'],
            ['iuvPagamento'],
            ['iuv'],
            ['iuvAvviso'],
            ['identificativoUnivocoVersamento'],
            ['rpt', 'datiVersamento', 'identificativoUnivocoVersamento'],
            ['rt', 'datiPagamento', 'identificativoUnivocoVersamento'],
        ];
        foreach ($numeroPaths as $path) {
            $value = $this->extractStringByPath($response, $path);
            if ($value !== '') {
                $numeroAvviso = $value;
                break;
            }
        }

        // Fallback robusto: cerca ricorsivamente nei payload (GovPay puo variare struttura/chiavi).
        if ($iuv === '') {
            $iuv = $this->findFirstValueByKeysRecursive($response, [
                'iuv',
                'iuvPagamento',
                'iuv_pagamento',
                'identificativoUnivocoVersamento',
            ]);
        }
        if ($numeroAvviso === '') {
            $numeroAvviso = $this->findFirstValueByKeysRecursive($response, [
                'numeroAvviso',
                'numero_avviso',
                'iuvAvviso',
                'iuv_avviso',
                'noticeNumber',
                'notice_number',
            ]);
        }

        // Se uno dei due manca ancora, usa l'altro come fallback (stesso comportamento usato altrove).
        if ($iuv === '' && $numeroAvviso !== '') {
            $iuv = $numeroAvviso;
        }
        if ($numeroAvviso === '' && $iuv !== '') {
            $numeroAvviso = $iuv;
        }

        return [$iuv, $numeroAvviso];
    }

    private function findFirstValueByKeysRecursive(array $data, array $keys): string
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $data)) {
                $value = $data[$key];
                if (is_string($value) && trim($value) !== '') {
                    return trim($value);
                }
                if (is_int($value) || is_float($value)) {
                    return (string)$value;
                }
            }
        }

        foreach ($data as $value) {
            if (!is_array($value)) {
                continue;
            }
            $found = $this->findFirstValueByKeysRecursive($value, $keys);
            if ($found !== '') {
                return $found;
            }
        }

        return '';
    }

    private function resolveFrontofficePublicBaseUrl(?Request $request = null): string
    {
        $fromEnv = trim((string)(SettingsRepository::get('frontoffice', 'public_base_url', '')));
        if ($fromEnv !== '') {
            return rtrim($fromEnv, '/');
        }

        $fromBackoffice = trim((string)(SettingsRepository::get('backoffice', 'public_base_url', '')));
        if ($fromBackoffice !== '') {
            $normalized = rtrim($fromBackoffice, '/');
            if (str_ends_with(strtolower($normalized), '/backoffice')) {
                $normalized = substr($normalized, 0, -strlen('/backoffice'));
            }
            if ($normalized !== '') {
                return $normalized;
            }
        }

        if ($request !== null) {
            $uri = $request->getUri();
            $scheme = $uri->getScheme();
            $host = $uri->getHost();
            if ($scheme !== '' && $host !== '') {
                $port = $uri->getPort();
                $defaultPort = ($scheme === 'https' ? 443 : 80);
                $portSuffix = ($port !== null && $port !== $defaultPort) ? (':' . $port) : '';
                return $scheme . '://' . $host . $portSuffix;
            }
        }

        return '';
    }

    private function buildPdfDownloadUrl(
        string $frontofficeBaseUrl,
        string $idDominio,
        string $codiceFiscale,
        string $iuv,
        string $numeroAvviso
    ): string {
        $baseUrl = rtrim(trim($frontofficeBaseUrl), '/');
        if ($baseUrl === '') {
            return '';
        }

        $safeIuv = trim($iuv);
        $safeNumeroAvviso = trim($numeroAvviso);
        $safeCf = trim($codiceFiscale);
        $safeIdDominio = trim($idDominio);

        // /link/avviso lato frontoffice risolve tramite "numero avviso".
        // Preferiamo quindi numeroAvviso/iuvAvviso quando disponibile.
        $iuvForSignedLink = $safeNumeroAvviso !== '' ? $safeNumeroAvviso : $safeIuv;
        if ($iuvForSignedLink !== '' && $safeCf !== '') {
            $signedParams = $this->buildSignedLinkParams(['type' => 'avviso', 'cf' => $safeCf, 'iuv' => $iuvForSignedLink]);
            return $baseUrl . '/link/avviso?' . http_build_query($signedParams, '', '&', PHP_QUERY_RFC3986);
        }

        $numeroForClassicLink = $safeNumeroAvviso !== '' ? $safeNumeroAvviso : $iuvForSignedLink;
        if ($safeIdDominio !== '' && $numeroForClassicLink !== '') {
            return $baseUrl . '/avvisi/' . rawurlencode($safeIdDominio) . '/' . rawurlencode($numeroForClassicLink);
        }

        return '';
    }

    private function buildCheckoutStartUrl(
        string $frontofficeBaseUrl,
        string $codiceFiscale,
        string $iuv,
        string $numeroAvviso
    ): string {
        $baseUrl = rtrim(trim($frontofficeBaseUrl), '/');
        if ($baseUrl === '') {
            return '';
        }

        $safeCf = trim($codiceFiscale);
        $safeIuv = trim($iuv);
        $safeNumeroAvviso = trim($numeroAvviso);
        $checkoutIuv = $safeNumeroAvviso !== '' ? $safeNumeroAvviso : $safeIuv;

        if ($safeCf === '' || $checkoutIuv === '') {
            return '';
        }

        $signedParams = $this->buildSignedLinkParams([
            'type'   => 'checkout',
            'cf'     => $safeCf,
            'iuv'    => $checkoutIuv,
            'action' => 'checkout',
        ], 2592000 /* 30 giorni */);

        return $baseUrl . '/link/checkout?' . http_build_query($signedParams, '', '&', PHP_QUERY_RFC3986);
    }

    private function buildMultiratePdfUrl(string $frontofficeBaseUrl, string $numeroDocumento): string
    {
        $baseUrl = rtrim(trim($frontofficeBaseUrl), '/');
        if ($baseUrl === '' || $numeroDocumento === '') {
            return '';
        }
        $signedParams = $this->buildSignedLinkParams(['type' => 'documento', 'doc' => $numeroDocumento]);
        return $baseUrl . '/link/documento?' . http_build_query($signedParams, '', '&', PHP_QUERY_RFC3986);
    }

    private function extractStringByPath(array $data, array $path): string
    {
        $current = $data;
        foreach ($path as $segment) {
            if (!is_array($current) || !array_key_exists($segment, $current)) {
                return '';
            }
            $current = $current[$segment];
        }

        if (is_string($current)) {
            return trim($current);
        }
        if (is_int($current) || is_float($current)) {
            return (string)$current;
        }

        return '';
    }

    private function generateVincolatoId(string $prefix): string
    {
        $totalLen = 18;
        $suffixLen = max(1, $totalLen - strlen($prefix));
        // 9-digit date slot: YY(2) + DDD(3) + HH(2) + mm(2)
        $datePart = sprintf('%s%03d%s%s', date('y'), (int)date('z') + 1, date('H'), date('i'));
        if ($suffixLen >= 9) {
            $rand = '';
            for ($i = 0; $i < $suffixLen - 9; $i++) { $rand .= (string)random_int(0, 9); }
            return $prefix . $datePart . $rand;
        }
        $suffix = '';
        for ($i = 0; $i < $suffixLen; $i++) { $suffix .= (string)random_int(0, 9); }
        return $prefix . $suffix;
    }

    public function fetchPendenzaById(string $idPendenza): ?array
    {
        $backofficeUrl = SettingsRepository::get('govpay', 'backoffice_url', '');
        $idA2A = SettingsRepository::get('entity', 'id_a2a', '');
        if ($backofficeUrl === '' || $idA2A === '' || $idPendenza === '') {
            return null;
        }

        try {
            $username = SettingsRepository::get('govpay', 'user', '');
            $password = SettingsRepository::get('govpay', 'password', '');
            $guzzleOptions = [
                'headers' => ['Accept' => 'application/json'],
            ];
            if ($username !== '' && $password !== '') {
                $guzzleOptions['auth'] = [$username, $password];
            }

            $http = $this->makeHttpClient($guzzleOptions);
            $url = rtrim($backofficeUrl, '/') . '/pendenze/' . rawurlencode((string)$idA2A) . '/' . rawurlencode($idPendenza);
            $resp = $http->request('GET', $url);
            $data = json_decode((string)$resp->getBody(), true);
            return is_array($data) ? $data : null;
        } catch (\Throwable $e) {
            Logger::getInstance()->warning('Impossibile recuperare pendenza per notifiche', [
                'idPendenza' => $idPendenza,
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    /**
     * Notifiche registrate in datiAllegati.notifiche per più pendenze, con GET concorrenti.
     * Pendenza non recuperabile → null (esito sconosciuto, distinto da "nessuna notifica").
     *
     * @param list<string> $idPendenze
     * @return array<string,list<array<string,mixed>>|null> idPendenza => notifiche
     */
    public function fetchNotifichePendenze(array $idPendenze, int $concorrenza = 8): array
    {
        $backofficeUrl = rtrim((string)SettingsRepository::get('govpay', 'backoffice_url', ''), '/');
        $idA2A = (string)SettingsRepository::get('entity', 'id_a2a', '');
        $idPendenze = array_values(array_unique(array_filter($idPendenze, static fn($id) => $id !== '')));
        $out = array_fill_keys($idPendenze, null);
        if ($backofficeUrl === '' || $idA2A === '' || $idPendenze === []) {
            return $out;
        }

        $http = $this->makeHttpClient(array_merge(
            ['headers' => ['Accept' => 'application/json']],
            GovPayClientFactory::basicAuthOptions()
        ));
        $requests = static function () use ($http, $backofficeUrl, $idA2A, $idPendenze) {
            foreach ($idPendenze as $id) {
                yield $id => static fn() => $http->getAsync($backofficeUrl . '/pendenze/' . rawurlencode($idA2A) . '/' . rawurlencode($id));
            }
        };
        $pool = new \GuzzleHttp\Pool($http, $requests(), [
            'concurrency' => $concorrenza,
            'fulfilled' => static function (\Psr\Http\Message\ResponseInterface $resp, string $id) use (&$out) {
                $data = json_decode((string)$resp->getBody(), true);
                if (is_array($data)) {
                    $notifiche = $data['datiAllegati']['notifiche'] ?? [];
                    $out[$id] = is_array($notifiche) ? array_values(array_filter($notifiche, 'is_array')) : [];
                }
            },
            'rejected' => static function (\Throwable $e, string $id) {
                Logger::getInstance()->warning('Impossibile recuperare pendenza per notifiche', [
                    'idPendenza' => $id,
                    'error' => $e->getMessage(),
                ]);
            },
        ]);
        $pool->promise()->wait();
        return $out;
    }

    /**
     * Cerca una pendenza per IUV/numeroAvviso usando l'endpoint di lista GovPay.
     * Restituisce il primo risultato trovato o null.
     *
     * Endpoint: GET /pendenze?idA2A={idA2A}&idDominio={idDominio}&iuv={iuv}
     */
    public function fetchPendenzaByNumeroAvviso(string $numeroAvviso, string $idDominio = ''): ?array
    {
        $backofficeUrl = SettingsRepository::get('govpay', 'backoffice_url', '');
        $idA2A         = SettingsRepository::get('entity', 'id_a2a', '');
        if ($backofficeUrl === '' || $idA2A === '' || $numeroAvviso === '') {
            return null;
        }
        if ($idDominio === '') {
            $idDominio = SettingsRepository::get('entity', 'id_dominio', '');
        }

        try {
            $query = array_filter([
                'idA2A'              => $idA2A,
                'idDominio'          => $idDominio ?: null,
                'iuv'                => $numeroAvviso,
                'risultatiPerPagina' => 1,
            ], static fn($v) => $v !== null && $v !== '');

            $dataArr = $this->callBackofficeFindPendenze($query);

            // La risposta può essere una lista diretta o wrappata in 'risultati'/'pendenze'
            $items = null;
            foreach (['risultati', 'pendenze', 'items', 'data'] as $key) {
                if (isset($dataArr[$key]) && is_array($dataArr[$key])) {
                    $items = $dataArr[$key];
                    break;
                }
            }
            // Alcuni endpoint restituiscono direttamente l'array di pendenze
            if ($items === null && isset($dataArr[0])) {
                $items = $dataArr;
            }

            if (is_array($items) && count($items) > 0) {
                return $items[0];
            }
        } catch (\Throwable $e) {
            Logger::getInstance()->warning('fetchPendenzaByNumeroAvviso fallito', [
                'numeroAvviso' => $numeroAvviso,
                'error'        => $e->getMessage(),
            ]);
        }
        return null;
    }

    private function resolveEmbeddedLogoPath(): string
    {
        $logoSrc = trim((string)(SettingsRepository::get('ui', 'logo_src', '')));
        if ($logoSrc === '') {
            return '';
        }

        // Path assoluto nel filesystem del container
        if ($logoSrc[0] !== '/' && preg_match('/^[A-Za-z]:[\\\\\/]/', $logoSrc) !== 1) {
            return '';
        }

        // URL remoto non embeddabile via file path
        if (preg_match('/^https?:\/\//i', $logoSrc) === 1) {
            return '';
        }

        // APP_LOGO_SRC tipicamente e '/img/...': nel container i file stanno in /var/www/html/public
        if (str_starts_with($logoSrc, '/img/') || str_starts_with($logoSrc, '/assets/')) {
            $candidate = '/var/www/html/public' . $logoSrc;
            if (is_file($candidate)) {
                return $candidate;
            }
        }

        // Fallback: prova direttamente il path indicato
        if (is_file($logoSrc)) {
            return $logoSrc;
        }

        return '';
    }

    /**
     * Genera parametri per un link firmato stateless (HMAC-SHA256) con scadenza 2 anni.
     * Usa la variabile d'ambiente FRONTOFFICE_LINK_SIGNING_KEY come secret.
     * @param int $ttlSeconds Durata validità in secondi (default: 63072000 = 2 anni)
     */
    private function buildSignedLinkParams(array $params, int $ttlSeconds = 31536000 /* 60*60*24*365 = 1 anno */): array
    {
        $signingKey = (string)(getenv('FRONTOFFICE_LINK_SIGNING_KEY') ?: '');
        if ($signingKey === '') {
            throw new \RuntimeException('FRONTOFFICE_LINK_SIGNING_KEY non configurata — impossibile generare o verificare link firmati');
        }
        $expires = time() + $ttlSeconds;
        $params['expires'] = (string)$expires;
        ksort($params);
        $payload = http_build_query($params, '', '&', PHP_QUERY_RFC3986);
        $sig = hash_hmac('sha256', $payload, $signingKey);
        return array_merge($params, ['sig' => $sig]);
    }

    /**
     * Promemoria stampabile per una marca da bollo (legacy) non pagata: QR code con link firmato
     * a /link/checkout del frontoffice, che avvia il pagamento dal portale (checkout GovPay).
     * Mai codice avviso pagoPA standard (PAGOPA|002|...): l'avviso MBT non è pagabile presso PSP
     * (paGetPayment v1 → PAA_SEMANTICA).
     */
    public function promemoriaBollo(Request $request, Response $response, array $args): Response
    {
        $idPendenza = trim((string)($args['idPendenza'] ?? ''));
        $pendenza = $idPendenza !== '' ? $this->fetchPendenzaById($idPendenza) : null;
        if (!is_array($pendenza) || !$this->isBolloTipo($this->extractIdTipoFromPendenza($pendenza))) {
            $response->getBody()->write('Marca da bollo non trovata');
            return $response->withStatus(404);
        }
        $stato = strtoupper((string)($pendenza['stato'] ?? ''));
        if ($stato !== 'NON_ESEGUITA') {
            $response->getBody()->write('Marca da bollo non pagabile (stato ' . htmlspecialchars($stato, ENT_QUOTES, 'UTF-8') . ')');
            return $response->withStatus(409);
        }
        [$iuv, $numeroAvviso] = $this->extractIuvAndNumeroAvviso($pendenza);
        $cfDeb = strtoupper(trim((string)($pendenza['soggettoPagatore']['identificativo'] ?? '')));
        try {
            $qrString = $this->buildCheckoutStartUrl($this->resolveFrontofficePublicBaseUrl($request), $cfDeb, (string)$iuv, (string)$numeroAvviso);
        } catch (\RuntimeException $e) {
            $qrString = '';
        }
        if ($qrString === '') {
            $response->getBody()->write('Link di pagamento non disponibile: verifica URL pubblico frontoffice e chiave di firma.');
            return $response->withStatus(503);
        }
        $importo = (float)($pendenza['importo'] ?? 0);
        $scadenza = '';
        $rawScadenza = (string)($pendenza['dataScadenza'] ?? '');
        if (preg_match('/^\d{4}-\d{2}-\d{2}/', $rawScadenza)) {
            $scadenza = date('d/m/Y', (int)strtotime(substr($rawScadenza, 0, 10)));
        }
        $desc = [];
        foreach ((array)($pendenza['voci'] ?? []) as $v) {
            $d = is_array($v) ? trim((string)($v['descrizione'] ?? '')) : '';
            if ($d !== '') {
                $desc[] = mb_substr($d, 0, 200);
            }
        }
        return $this->twig->render($response, 'pagamenti/promemoria-bollo.html.twig', [
            'importoEur'   => number_format($importo, 2, ',', '.'),
            'causale'      => mb_substr(trim((string)($pendenza['causale'] ?? '')), 0, 140),
            'cfDeb'        => $cfDeb,
            'scadenza'     => $scadenza,
            'desc'         => $desc,
            'qrString'     => $qrString,
            // buildCheckoutStartUrl firma il link per 30 giorni
            'scadenzaLink' => date('d/m/Y', time() + 2592000),
        ]);
    }

    private function isBolloTipo(string $idTipoPendenza): bool
    {
        if ($idTipoPendenza === '') {
            return false;
        }
        $bolloIdTipo = SettingsRepository::get('frontoffice', 'bollo_tipo_pendenza', '') ?: 'BOLLOT';
        return strcasecmp($idTipoPendenza, (string)$bolloIdTipo) === 0;
    }

    /**
     * Invia notifiche email e/o App IO dopo la creazione di una pendenza.
     * Estratto da create() per essere riusabile dal frontoffice sidecar.
     * Non scrive in $_SESSION — ritorna un array con gli esiti.
     *
     * @param array $pendenzaData  causale, importo, iuv?, numeroAvviso?, dataScadenza?
     * @return array{email:string, app_io:string}  valori: 'OK' | 'error' | 'skipped'
     */
    public function sendCreationNotifications(
        string  $idPendenza,
        string  $email,
        string  $anagrafica,
        string  $identificativo,
        string  $tipoSog,
        array   $pendenzaData,
        ?Request $request = null
    ): array {
        $result = ['email' => 'skipped', 'app_io' => 'skipped'];

        // Marca da bollo (legacy): avviso non pagabile presso PSP (paGetPayment v1 → PAA_SEMANTICA),
        // email/App IO con avviso e link PDF fuorvianti. Il cittadino paga subito dal portale.
        if ($this->isBolloTipo((string)($pendenzaData['idTipoPendenza'] ?? ''))) {
            return $result;
        }

        $iuv          = (string)($pendenzaData['iuv'] ?? '');
        $numeroAvviso = (string)($pendenzaData['numeroAvviso'] ?? '');

        // Recupera iuv/numeroAvviso se mancanti
        if (($iuv === '' || $numeroAvviso === '') && $idPendenza !== '') {
            $fetched = $this->fetchPendenzaById($idPendenza);
            if (is_array($fetched)) {
                [$fetchedIuv, $fetchedNumero] = $this->extractIuvAndNumeroAvviso($fetched);
                if ($iuv === '') {
                    $iuv = $fetchedIuv;
                }
                if ($numeroAvviso === '') {
                    $numeroAvviso = $fetchedNumero;
                }
            }
        }

        $frontofficeUrl = $this->resolveFrontofficePublicBaseUrl($request);
        $idDominio      = (string)(SettingsRepository::get('entity', 'id_dominio', ''));
        $pdfUrl         = '';
        $paymentUrl     = '';

        if ($frontofficeUrl !== '') {
            $paymentUrl = $this->buildCheckoutStartUrl($frontofficeUrl, $identificativo, $iuv, $numeroAvviso);
            $pdfUrl     = $this->buildPdfDownloadUrl($frontofficeUrl, $idDominio, $identificativo, $iuv, $numeroAvviso);
        }

        // Email
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            try {
                $mailer             = \App\Services\MailerService::forSuite('backoffice');
                $emailData          = array_merge(['causale' => '', 'importo' => 0], $pendenzaData, [
                    'iuv'          => $iuv,
                    'numeroAvviso' => $numeroAvviso,
                ]);
                $notificationResult = $mailer->sendPendenzaCreatedNotification(
                    $email,
                    $anagrafica,
                    $emailData,
                    (string)SettingsRepository::get('entity', 'name', 'GIL'),
                    $pdfUrl,
                    $paymentUrl,
                    $this->resolveEmbeddedLogoPath()
                );
                if ($notificationResult['esito'] === 'OK') {
                    $this->addNotificationToPendenza($idPendenza, $notificationResult);
                    $result['email'] = 'OK';
                } else {
                    $result['email'] = 'error';
                }
            } catch (\Throwable $e) {
                Logger::getInstance()->error('sendCreationNotifications: eccezione email', [
                    'idPendenza' => $idPendenza,
                    'error'      => $e->getMessage(),
                ]);
                $result['email'] = 'error';
            }
        }

        // App IO
        if ($idPendenza !== '' && $identificativo !== '' && $tipoSog === 'F') {
            try {
                $ioRepo    = new \App\Database\IoServiceRepository();
                $ioService = $ioRepo->getTipologiaService($pendenzaData['idTipoPendenza'] ?? '') ?? $ioRepo->findDefault();
                if ($ioService) {
                    $ioSvc   = new \App\Services\AppIoService();
                    $noticeNum = preg_replace('/\D/', '', $numeroAvviso !== '' ? $numeroAvviso : $iuv);
                    $paymentData = null;
                    if (strlen((string)$noticeNum) === 18) {
                        $paymentData = [
                            'noticeNumber'        => $noticeNum,
                            'amount'              => (int)round((float)($pendenzaData['importo'] ?? 0) * 100),
                            'invalidAfterDueDate' => !empty($pendenzaData['dataScadenza']),
                        ];
                    }
                    $dueDate = ($pendenzaData['dataScadenza'] ?? '') !== '' ? $pendenzaData['dataScadenza'] : null;
                    if ($dueDate !== null && strlen((string)$dueDate) === 10) {
                        $dueDate .= 'T00:00:00Z';
                    }
                    $markdown  = "## Pendenza PagoPA\n\n";
                    $markdown .= '**Causale**: ' . ($pendenzaData['causale'] ?? '') . "\n\n";
                    $markdown .= '**Importo**: € ' . number_format((float)($pendenzaData['importo'] ?? 0), 2, ',', '.') . "\n\n";
                    if ($iuv !== '') {
                        $markdown .= '**IUV**: ' . $iuv . "\n\n";
                    }
                    if (!empty($pendenzaData['dataScadenza'])) {
                        $markdown .= '**Scadenza**: ' . $pendenzaData['dataScadenza'] . "\n\n";
                    }
                    if ($pdfUrl !== '') {
                        $markdown .= '[Scarica il PDF](' . $pdfUrl . ')' . "\n\n";
                    }
                    $ioResult = $ioSvc->sendMessage(
                        $ioService['api_key_primaria'],
                        $identificativo,
                        'Pendenza PagoPA - ' . substr((string)($pendenzaData['causale'] ?? ''), 0, 100),
                        $markdown,
                        $dueDate,
                        $paymentData
                    );
                    if ($ioResult['esito'] === 'OK') {
                        $this->addNotificationToPendenza($idPendenza, [
                            'timestamp'   => date('Y-m-d H:i:s'),
                            'esito'       => 'OK',
                            'canale'      => 'app_io',
                            'destinatario'=> $ioResult['id'] ?? 'N/A',
                            'message_id'  => $ioResult['id'] ?? null,
                        ]);
                        $result['app_io'] = 'OK';
                    } else {
                        $result['app_io'] = 'error';
                    }
                }
            } catch (\Throwable $e) {
                Logger::getInstance()->error('sendCreationNotifications: eccezione App IO', [
                    'idPendenza' => $idPendenza,
                    'error'      => $e->getMessage(),
                ]);
                $result['app_io'] = 'error';
            }
        }

        return $result;
    }

    /**
     * Scarica il PDF avviso da GovPay Backoffice v1 e ritorna la Guzzle response.
     * Estratto da downloadAvviso() per essere riusabile da FrontofficeApiController.
     * Usa makeHttpClient() — TLS + retry cURL 35 inclusi.
     *
     * @throws \GuzzleHttp\Exception\GuzzleException
     */
    public function fetchAvvisoPdfResponse(string $idDominio, string $numeroAvviso): \Psr\Http\Message\ResponseInterface
    {
        $backofficeUrl = rtrim((string)SettingsRepository::get('govpay', 'backoffice_url', ''), '/');
        $url = $backofficeUrl . '/avvisi/' . rawurlencode($idDominio) . '/' . rawurlencode($numeroAvviso);
        $opts = array_merge(
            ['headers' => ['Accept' => 'application/pdf']],
            GovPayClientFactory::basicAuthOptions()
        );
        return $this->makeHttpClient()->request('GET', $url, $opts);
    }

    /**
     * Scarica il PDF avvisi documento (multi-rata) da GovPay Pendenze v2 e ritorna la Guzzle response.
     * Estratto per essere riusabile da FrontofficeApiController.
     * Usa makeHttpClient() — TLS + retry cURL 35 inclusi.
     *
     * @throws \GuzzleHttp\Exception\GuzzleException
     */
    public function fetchDocumentoPdfResponse(string $idDominio, string $numeroDocumento): \Psr\Http\Message\ResponseInterface
    {
        $pendenzeUrl = rtrim((string)SettingsRepository::get('govpay', 'pendenze_url', ''), '/');
        if ($pendenzeUrl === '') {
            throw new \RuntimeException('GOVPAY_PENDENZE_URL non configurata');
        }
        $url  = $pendenzeUrl . '/documenti/' . rawurlencode($idDominio) . '/' . rawurlencode($numeroDocumento) . '/avvisi';
        $opts = array_merge(
            ['headers' => ['Accept' => 'application/pdf']],
            GovPayClientFactory::basicAuthOptions()
        );
        return $this->makeHttpClient()->request('GET', $url, $opts);
    }

    /**
     * Recupera una pendenza tramite numero avviso usando HTTP diretto (non SDK generato).
     * Il client SDK fallisce su tipoBollo='01' (si aspetta 'Imposta di bollo').
     * Usa GET /avvisi/{idDominio}/{numeroAvviso} con makeHttpClient() + basicAuthOptions().
     *
     * @return array|null pendenza raw da GovPay, oppure null se non trovata
     */
    public function fetchPendenzaByAvvisoRaw(string $idDominio, string $numeroAvviso): ?array
    {
        $backofficeUrl = rtrim((string)SettingsRepository::get('govpay', 'backoffice_url', ''), '/');
        if ($backofficeUrl === '' || $idDominio === '' || $numeroAvviso === '') {
            return null;
        }

        try {
            $opts = array_merge(
                ['headers' => ['Accept' => 'application/json']],
                GovPayClientFactory::basicAuthOptions()
            );
            $url  = $backofficeUrl . '/pendenze/byAvviso/' . rawurlencode($idDominio) . '/' . rawurlencode($numeroAvviso);
            $resp = $this->makeHttpClient()->request('GET', $url, $opts);
            $data = json_decode((string)$resp->getBody(), true);
            return is_array($data) ? $data : null;
        } catch (\GuzzleHttp\Exception\ClientException $e) {
            if ($e->getResponse()->getStatusCode() === 404) {
                return null;
            }
            Logger::getInstance()->warning('fetchPendenzaByAvvisoRaw errore', [
                'idDominio'    => $idDominio,
                'numeroAvviso' => $numeroAvviso,
                'error'        => $e->getMessage(),
            ]);
            return null;
        } catch (\Throwable $e) {
            Logger::getInstance()->warning('fetchPendenzaByAvvisoRaw errore', [
                'idDominio'    => $idDominio,
                'numeroAvviso' => $numeroAvviso,
                'error'        => $e->getMessage(),
            ]);
            return null;
        }
    }

    /**
     * Avvia il checkout GovPay per una singola pendenza via {govpay_checkout_url}/pagamenti.
     * Usa makeHttpClient() con TLS+auth da settings — stesso meccanismo di tutti gli altri metodi GovPay.
     *
     * @return string URL di redirect restituita da GovPay checkout
     * @throws \RuntimeException configurazione mancante o risposta inattesa
     * @throws \GuzzleHttp\Exception\GuzzleException
     */
    public function initiateGovPayCheckout(string $idPendenza, string $returnUrl): string
    {
        $checkoutUrl = rtrim((string)SettingsRepository::get('govpay', 'checkout_url', ''), '/');
        $idA2A       = (string)SettingsRepository::get('entity', 'id_a2a', '');

        if ($checkoutUrl === '' || $idA2A === '') {
            throw new \RuntimeException('GovPay checkout URL o ID_A2A non configurati');
        }

        $opts = array_merge(
            [
                'headers' => ['Content-Type' => 'application/json', 'Accept' => 'application/json'],
                'json'    => [
                    'pendenze'   => [['idA2A' => $idA2A, 'idPendenza' => $idPendenza]],
                    'urlRitorno' => $returnUrl,
                ],
            ],
            GovPayClientFactory::basicAuthOptions()
        );

        try {
            $resp = $this->makeHttpClient()->request('POST', $checkoutUrl . '/pagamenti', $opts);
        } catch (\GuzzleHttp\Exception\BadResponseException $e) {
            // Come su main (stack senza http_errors): ogni risposta HTTP non-201, 4xx o 5xx, e' la
            // stessa RuntimeException "Risposta inattesa" -> 404 lato frontoffice API, che ripiega su
            // pagoPA standard. Solo lo status: il messaggio Guzzle contiene URL ed estratto del corpo.
            throw new \RuntimeException('Risposta inattesa da GovPay checkout: HTTP ' . $e->getResponse()->getStatusCode(), 0, $e);
        }
        $status = $resp->getStatusCode();

        if ($status !== 201) {
            throw new \RuntimeException('Risposta inattesa da GovPay checkout: HTTP ' . $status);
        }

        $data     = json_decode((string)$resp->getBody(), true);
        $redirect = trim((string)($data['redirect'] ?? ''));

        if ($redirect === '') {
            throw new \RuntimeException('GovPay checkout: redirect URL mancante nella risposta');
        }

        return $redirect;
    }

    /**
     * Recupera la ricevuta RT della pendenza senza che il chiamante debba conoscere IUV/CCP.
     * Usa fetchPendenzaById() + buildReceiptPathLookup() per risolvere il path GovPay.
     *
     * @throws \RuntimeException se la pendenza non è trovata o non ha ricevuta
     * @throws \GuzzleHttp\Exception\GuzzleException
     */
    public function fetchRicevutaPdfForPendenza(string $idPendenza): \Psr\Http\Message\ResponseInterface
    {
        $pendenza = $this->fetchPendenzaById($idPendenza);
        if (!is_array($pendenza)) {
            throw new \RuntimeException('Pendenza non trovata');
        }

        $idDominio = trim((string)($pendenza['idDominio'] ?? $pendenza['dominio']['idDominio'] ?? SettingsRepository::get('entity', 'id_dominio', '')));

        $rppPaths = $this->buildReceiptPathLookup($pendenza);
        $rppPath = !empty($rppPaths) ? reset($rppPaths) : '';

        if ($rppPath === '') {
            throw new \RuntimeException('Ricevuta non disponibile per questa pendenza');
        }

        // rppPath ha formato /rpp/{idDominio}/{iuv}/{ccp} — lo stesso usato dal template backoffice
        $segments = explode('/', ltrim($rppPath, '/'));
        // segments: ['rpp', idDominio, iuv, ccp]
        if (count($segments) < 4 || $segments[0] !== 'rpp') {
            throw new \RuntimeException('Formato path ricevuta non riconosciuto: ' . $rppPath);
        }
        $pathIdDominio = rawurldecode($segments[1]);
        $iuv = rawurldecode($segments[2]);
        $ccp = rawurldecode($segments[3]);

        if ($idDominio === '') {
            $idDominio = $pathIdDominio;
        }

        return $this->fetchRicevutaPdfResponse($idDominio, $iuv, $ccp);
    }

    /**
     * Scarica il PDF ricevuta (RT) da GovPay Backoffice v1 e ritorna la Guzzle response.
     * Estratto da downloadRicevuta() per essere riusabile da FrontofficeApiController.
     * Prova Backoffice v1 /rpp/{iuv}/{ccp}/rt; fallback a Pendenze v2 se configurata.
     * Usa makeHttpClient() — TLS + retry cURL 35 inclusi.
     *
     * @throws \GuzzleHttp\Exception\GuzzleException
     */
    public function fetchRicevutaPdfResponse(string $idDominio, string $iuv, string $ccp): \Psr\Http\Message\ResponseInterface
    {
        $backofficeUrl = rtrim((string)SettingsRepository::get('govpay', 'backoffice_url', ''), '/');
        $pendenzeUrl   = rtrim((string)SettingsRepository::get('govpay', 'pendenze_url', ''), '/');
        $opts = array_merge(
            ['headers' => ['Accept' => 'application/pdf']],
            GovPayClientFactory::basicAuthOptions()
        );
        $http = $this->makeHttpClient();
        $lastEx = null;

        if ($backofficeUrl !== '') {
            try {
                $url = $backofficeUrl . '/rpp/' . rawurlencode($idDominio) . '/' . rawurlencode($iuv) . '/' . rawurlencode($ccp) . '/rt';
                return $http->request('GET', $url, $opts);
            } catch (ClientException $e) {
                $lastEx = $e;
                // 4xx → prova fallback Pendenze v2
            }
        }

        if ($pendenzeUrl !== '') {
            $url = $pendenzeUrl . '/rpp/' . rawurlencode($idDominio) . '/' . rawurlencode($iuv) . '/' . rawurlencode($ccp) . '/rt';
            return $http->request('GET', $url, $opts);
        }

        if ($lastEx !== null) {
            throw $lastEx;
        }
        throw new \RuntimeException('GOVPAY_BACKOFFICE_URL e GOVPAY_PENDENZE_URL non configurati');
    }

    public function addNotificationToPendenza(string $idPendenza, array $notificationData, ?string $storicoOperazione = null): bool
    {
        $backofficeUrl = SettingsRepository::get('govpay', 'backoffice_url', '');
        $idA2A = SettingsRepository::get('entity', 'id_a2a', '');
        
        if ($backofficeUrl === '' || $idA2A === '') {
            return false;
        }
        
        try {
            // 1) Recupera la pendenza corrente
            $http = $this->makeHttpClient();
            $getUrl = rtrim($backofficeUrl, '/') . '/pendenze/' . rawurlencode($idA2A) . '/' . rawurlencode($idPendenza);
            $resp = $http->request('GET', $getUrl, ['headers' => ['Accept' => 'application/json']]);
            $pendenza = json_decode((string)$resp->getBody(), true);
            
            if (!is_array($pendenza)) {
                return false;
            }
            
            // 2) Prepara il payload per il PUT
            $allowedKeys = [
                'numeroAvviso','tassonomia','dataValidita','datiAllegati','tassonomiaAvviso','importo','dataScadenza',
                'dataPromemoriaScadenza','idUnitaOperativa','idDominio','allegati','dataCaricamento','annoRiferimento',
                'divisione','nome','causale','soggettoPagatore','dataNotificaAvviso','cartellaPagamento','documento',
                'proprieta','direzione','idTipoPendenza','voci'
            ];
            $put = array_intersect_key($pendenza, array_flip($allowedKeys));

            if (empty($put['idTipoPendenza']) && !empty($pendenza['tipoPendenza']['idTipoPendenza'])) {
                $put['idTipoPendenza'] = (string)$pendenza['tipoPendenza']['idTipoPendenza'];
            }

            $hasBolloVoce = false;
            if (!empty($put['voci']) && is_array($put['voci'])) {
                foreach ($put['voci'] as &$voce) {
                    if (!is_array($voce)) {
                        continue;
                    }

                    unset($voce['indice'], $voce['stato']);

                    if (
                        !empty($voce['tipoBollo']) ||
                        !empty($voce['hashDocumento']) ||
                        !empty($voce['provinciaResidenza'])
                    ) {
                        $hasBolloVoce = true;
                        $voce['tipoBollo'] = $this->normalizeTipoBolloForBackoffice((string)($voce['tipoBollo'] ?? ''));
                        if ($voce['tipoBollo'] === '') {
                            $voce['tipoBollo'] = '01';
                        }

                        if (empty($voce['hashDocumento'])) {
                            $seed = (string)($voce['descrizione'] ?? '') . '|' . (string)($voce['idVocePendenza'] ?? uniqid('', true));
                            $voce['hashDocumento'] = base64_encode(hash('sha256', $seed, true));
                        }

                        $prov = strtoupper(trim((string)($voce['provinciaResidenza'] ?? '')));
                        if ($prov !== '') {
                            $voce['provinciaResidenza'] = $prov;
                        }
                    }
                }
                unset($voce);
            }

            if ($hasBolloVoce && empty($put['tassonomiaAvviso'])) {
                $put['tassonomiaAvviso'] = 'Imposte e tasse';
            }
            
            // 3) Aggiorna datiAllegati con le informazioni della notifica
            $put['datiAllegati'] = $put['datiAllegati'] ?? [];
            if (!isset($put['datiAllegati']['notifiche']) || !is_array($put['datiAllegati']['notifiche'])) {
                $put['datiAllegati']['notifiche'] = [];
            }
            
            $put['datiAllegati']['notifiche'][] = [
                'timestamp' => $notificationData['timestamp'] ?? date('Y-m-d H:i:s'),
                'tipo' => $notificationData['tipo'] ?? 'creazione_pendenza',
                'canale' => $notificationData['canale'] ?? 'email',
                'destinatario' => $notificationData['destinatario'] ?? '',
                'esito' => $notificationData['esito'] ?? 'OK',
                'message_id' => $notificationData['message_id'] ?? null,
                'errore' => $notificationData['errore'] ?? null,
            ];

            if ($storicoOperazione !== null && $storicoOperazione !== '') {
                if (!isset($put['datiAllegati']['storico']) || !is_array($put['datiAllegati']['storico'])) {
                    $put['datiAllegati']['storico'] = [];
                }
                $put['datiAllegati']['storico'][] = [
                    'data' => date('Y-m-d H:i:s'),
                    'operatore' => $this->getCurrentOperatorString(),
                    'operazione' => $storicoOperazione,
                ];
            }
            
            // 4) Rimuovi campi non consentiti nel body
            // @phpstan-ignore-next-line unset.offset (idPendenza/idA2A non sono in $allowedKeys quindi $put non li contiene mai per costruzione: unset difensivo, no-op voluto a protezione di futuri cambi ad $allowedKeys)
            unset($put['idPendenza'], $put['idA2A']);
            
            // 5) Assicura che idDominio sia presente (obbligatorio)
            if (empty($put['idDominio'])) {
                $put['idDominio'] = SettingsRepository::get('entity', 'id_dominio', '');
            }
            
            // 6) Invia il PUT
            $result = $this->sendPendenzaToBackoffice($put, $idPendenza);
            return $result['success'] ?? false;
            
        } catch (\Throwable $e) {
            Logger::getInstance()->error('Errore aggiornamento datiAllegati per notifica', [
                'idPendenza' => $idPendenza,
                'exception' => $e->getMessage()
            ]);
            return false;
        }
    }
}

