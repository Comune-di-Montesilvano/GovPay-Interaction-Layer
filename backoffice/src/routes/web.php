<?php
declare(strict_types=1);
/**
 * SPDX-License-Identifier: EUPL-1.2
 * License: European Union Public Licence v1.2 (EUPL-1.2)
 */

use App\Auth\UserRepository;
use App\Config\SettingsRepository;
use App\Controllers\BackupController;
use App\Controllers\ConfigurazioneController;
use App\Controllers\HomeController;
use App\Controllers\IncassiTassonomiaController;
use App\Controllers\MarcheBolloController;
use App\Controllers\FlussiController;
use App\Controllers\ReportRagioneriaController;
use App\Controllers\MappingPendenzeController;
use App\Controllers\CronController;
use App\Controllers\ReportTefaController;
use App\Controllers\FrontofficeApiController;
use App\Controllers\ImpostazioniController;
use App\Controllers\PendenzeController;
use App\Controllers\SetupController;
use App\Controllers\StatisticheController;
use App\Controllers\UsersController;
use App\Database\EntrateRepository;
use App\Database\PendenzaTemplateRepository;
use App\Database\UserGroupRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\App;
use Slim\Exception\HttpInternalServerErrorException;
use Slim\Exception\HttpNotFoundException;
use Slim\Views\Twig;

return function (App $app, Twig $twig): void {

    // ── Health check (no auth, usato da Docker healthcheck e depends_on) ─────
    $app->get('/health', function (Request $request, Response $response): Response {
        $resp = new \Slim\Psr7\Response(200);
        $resp->getBody()->write(json_encode(['status' => 'ok']));
        return $resp->withHeader('Content-Type', 'application/json');
    });

    // ── Setup Wizard (accessibile senza autenticazione, bypassato da SetupMiddleware) ──
    $app->get('/setup', function (Request $request, Response $response) use ($twig): Response {
        return (new SetupController($twig))->welcome($request, $response);
    });
    $app->get('/setup/step/{step:[1-7]}', function (Request $request, Response $response, array $args) use ($twig): Response {
        return (new SetupController($twig))->showStep($request, $response, $args);
    });
    $app->post('/setup/step/{step:[1-7]}', function (Request $request, Response $response, array $args) use ($twig): Response {
        return (new SetupController($twig))->saveStep($request, $response, $args);
    });
    $app->post('/setup/complete', function (Request $request, Response $response) use ($twig): Response {
        return (new SetupController($twig))->complete($request, $response);
    });
    $app->get('/setup/done', function (Request $request, Response $response) use ($twig): Response {
        return (new SetupController($twig))->done($request, $response);
    });
    $app->get('/setup/error', function (Request $request, Response $response) use ($twig): Response {
        return (new SetupController($twig))->error($request, $response);
    });
    $app->get('/setup/restore', function (Request $request, Response $response) use ($twig): Response {
        return (new SetupController($twig))->restoreForm($request, $response);
    });
    $app->post('/setup/restore', function (Request $request, Response $response) use ($twig): Response {
        return (new SetupController($twig))->restoreUpload($request, $response);
    });
    $app->get('/setup/restore/review', function (Request $request, Response $response) use ($twig): Response {
        return (new SetupController($twig))->restoreReview($request, $response);
    });
    $app->post('/setup/restore/confirm', function (Request $request, Response $response) use ($twig): Response {
        return (new SetupController($twig))->restoreConfirm($request, $response);
    });

    // ── Stato per il servizio compose post-deploy-check (solo GET, Bearer MASTER_TOKEN) ──
    $app->group('/api/internal', function (\Slim\Routing\RouteCollectorProxy $group) {
        $group->get('/deploy-check', function (Request $request, Response $response): Response {
            return (new \App\Controllers\DeployCheckController())->status($request, $response);
        });
    })->add(new \App\Middleware\BearerTokenMiddleware(false));

    // ── API interna ed API frontoffice: endpoint protetti da BearerTokenMiddleware ──
    $app->group('/api/frontoffice', function (\Slim\Routing\RouteCollectorProxy $group) use ($twig) {
        $group->get('/config', function (Request $request, Response $response) use ($twig): Response {
            return (new ImpostazioniController($twig))->getFrontofficeConfig($request, $response);
        });
        $group->get('/tipologie', function (Request $request, Response $response) use ($twig): Response {
            return (new FrontofficeApiController($twig))->getTipologie($request, $response);
        });
        $group->get('/pendenza-templates', function (Request $request, Response $response) use ($twig): Response {
            return (new FrontofficeApiController($twig))->getPendenzaTemplates($request, $response);
        });
        $group->get('/pendenze', function (Request $request, Response $response) use ($twig): Response {
            return (new FrontofficeApiController($twig))->findPendenze($request, $response);
        });
        $group->get('/pendenze/avviso/{idDominio}/{numeroAvviso}', function (Request $request, Response $response, array $args) use ($twig): Response {
            return (new FrontofficeApiController($twig))->getPendenzaByAvviso($request, $response, $args);
        });
        $group->get('/pendenze/{idPendenza}/ricevuta', function (Request $request, Response $response, array $args) use ($twig): Response {
            return (new FrontofficeApiController($twig))->getRicevutaByPendenza($request, $response, $args);
        });
        $group->get('/pendenze/{idPendenza}', function (Request $request, Response $response, array $args) use ($twig): Response {
            return (new FrontofficeApiController($twig))->getPendenza($request, $response, $args);
        });
        $group->post('/pendenze', function (Request $request, Response $response) use ($twig): Response {
            return (new FrontofficeApiController($twig))->createPendenza($request, $response);
        });
        $group->post('/carrello/checkout', function (Request $request, Response $response) use ($twig): Response {
            return (new FrontofficeApiController($twig))->checkoutCarrello($request, $response);
        });
        $group->post('/bollo/govpay-checkout', function (Request $request, Response $response) use ($twig): Response {
            return (new FrontofficeApiController($twig))->bolloGovpayCheckout($request, $response);
        });
        $group->post('/ebollo/richieste', function (Request $request, Response $response) use ($twig): Response {
            return (new FrontofficeApiController($twig))->ebolloCreaRichiesta($request, $response);
        });
        $group->post('/ebollo/stato', function (Request $request, Response $response) use ($twig): Response {
            return (new FrontofficeApiController($twig))->ebolloStato($request, $response);
        });
        $group->post('/ebollo/ricevuta', function (Request $request, Response $response) use ($twig): Response {
            return (new FrontofficeApiController($twig))->ebolloRicevuta($request, $response);
        });
        $group->post('/ebollo/elenco', function (Request $request, Response $response) use ($twig): Response {
            return (new FrontofficeApiController($twig))->ebolloElenco($request, $response);
        });
        $group->get('/ricevuta/{idDominio}/{iuv}/{ccp}', function (Request $request, Response $response, array $args) use ($twig): Response {
            return (new FrontofficeApiController($twig))->getRicevuta($request, $response, $args);
        });
        $group->get('/avviso/{idDominio}/{numeroAvviso}', function (Request $request, Response $response, array $args) use ($twig): Response {
            return (new FrontofficeApiController($twig))->getAvvisoPdf($request, $response, $args);
        });
        $group->get('/documento/{numeroDocumento}/avvisi', function (Request $request, Response $response, array $args) use ($twig): Response {
            return (new FrontofficeApiController($twig))->getDocumentoPdf($request, $response, $args);
        });
        $group->post('/pendenze/{idPendenza}/notifiche', function (Request $request, Response $response, array $args) use ($twig): Response {
            return (new FrontofficeApiController($twig))->addNotificaToPendenza($request, $response, $args);
        });
        $group->post('/notifiche-pendenza-create', function (Request $request, Response $response) use ($twig): Response {
            return (new FrontofficeApiController($twig))->sendNotificheCreazionePendenza($request, $response);
        });
        $group->post('/rate-limit/check', function (Request $request, Response $response) use ($twig): Response {
            return (new FrontofficeApiController($twig))->rateLimitCheck($request, $response);
        });
        $group->get('/govpay-status', function (Request $request, Response $response) use ($twig): Response {
            return (new FrontofficeApiController($twig))->getGovpayStatus($request, $response);
        });
    })->add(new \App\Middleware\BearerTokenMiddleware(false));

    // ─────────────────────────────────────────────────────────────────────────────

    // ── Impostazioni (nuovo config panel, richiede auth) ──────────────────────────
    $app->get('/impostazioni', function (Request $request, Response $response) use ($twig): Response {
        return (new ImpostazioniController($twig))->index($request, $response);
    });
    $app->post('/impostazioni/generale/save', function (Request $request, Response $response) use ($twig): Response {
        return (new ImpostazioniController($twig))->saveGenerale($request, $response);
    });
    $app->post('/impostazioni/govpay/save', function (Request $request, Response $response) use ($twig): Response {
        return (new ImpostazioniController($twig))->saveGovpay($request, $response);
    });
    $app->post('/impostazioni/api-esterne/save', function (Request $request, Response $response) use ($twig): Response {
        return (new ImpostazioniController($twig))->saveApiEsterne($request, $response);
    });
    $app->post('/impostazioni/backoffice/save', function (Request $request, Response $response) use ($twig): Response {
        return (new ImpostazioniController($twig))->saveBackoffice($request, $response);
    });
    $app->post('/impostazioni/tefa/save', function (Request $request, Response $response) use ($twig): Response {
        return (new ImpostazioniController($twig))->saveTefa($request, $response);
    });
    $app->post('/impostazioni/frontoffice/save', function (Request $request, Response $response) use ($twig): Response {
        return (new ImpostazioniController($twig))->saveFrontoffice($request, $response);
    });
    $app->post('/impostazioni/debug/save', function (Request $request, Response $response) use ($twig): Response {
        return (new ImpostazioniController($twig))->saveDebug($request, $response);
    });
    $app->post('/impostazioni/sicurezza/rotate-encryption-key', function (Request $request, Response $response) use ($twig): Response {
        return (new ImpostazioniController($twig))->rotateEncryptionKey($request, $response);
    });
    $app->get('/impostazioni/sicurezza/encrypted-keys', function (Request $request, Response $response) use ($twig): Response {
        return (new ImpostazioniController($twig))->getEncryptedSettingsKeys($request, $response);
    });
    $app->post('/impostazioni/sicurezza/verify-password', function (Request $request, Response $response) use ($twig): Response {
        return (new ImpostazioniController($twig))->verifyPassword($request, $response);
    });
    $app->post('/impostazioni/sicurezza/show-encryption-key', function (Request $request, Response $response) use ($twig): Response {
        return (new ImpostazioniController($twig))->showEncryptionKey($request, $response);
    });

    $app->get('/impostazioni/govpay/test-connection', function (Request $request, Response $response) use ($twig): Response {
        return (new ImpostazioniController($twig))->testGovpayConnection($request, $response);
    });
    $app->get('/impostazioni/govpay/test-pendenze', function (Request $request, Response $response) use ($twig): Response {
        return (new ImpostazioniController($twig))->testGovpayPendenze($request, $response);
    });
    $app->get('/impostazioni/govpay/test-pagamenti', function (Request $request, Response $response) use ($twig): Response {
        return (new ImpostazioniController($twig))->testGovpayPagamenti($request, $response);
    });
    $app->get('/impostazioni/govpay/test-ragioneria', function (Request $request, Response $response) use ($twig): Response {
        return (new ImpostazioniController($twig))->testGovpayRagioneria($request, $response);
    });
    $app->get('/impostazioni/govpay/test-pendenze-patch', function (Request $request, Response $response) use ($twig): Response {
        return (new ImpostazioniController($twig))->testGovpayPendenzePatch($request, $response);
    });
    $app->get('/impostazioni/api-esterne/test-checkout', function (Request $request, Response $response) use ($twig): Response {
        return (new ImpostazioniController($twig))->testCheckout($request, $response);
    });
    $app->get('/impostazioni/api-esterne/test-ebollo', function (Request $request, Response $response) use ($twig): Response {
        return (new ImpostazioniController($twig))->testEBollo($request, $response);
    });
    $app->get('/impostazioni/api-esterne/test-payment-options', function (Request $request, Response $response) use ($twig): Response {
        return (new ImpostazioniController($twig))->testPaymentOptions($request, $response);
    });
    $app->get('/impostazioni/api-esterne/test-biz-events', function (Request $request, Response $response) use ($twig): Response {
        return (new ImpostazioniController($twig))->testBizEvents($request, $response);
    });
    $app->get('/impostazioni/api-esterne/test-tassonomie', function (Request $request, Response $response) use ($twig): Response {
        return (new ImpostazioniController($twig))->testTassonomie($request, $response);
    });
    $app->post('/impostazioni/backoffice/test-email', function (Request $request, Response $response) use ($twig): Response {
        return (new ImpostazioniController($twig))->testEmail($request, $response);
    });

    $app->post('/impostazioni/logo/upload', function (Request $request, Response $response) use ($twig): Response {
        return (new ImpostazioniController($twig))->uploadLogo($request, $response);
    });
    $app->post('/impostazioni/favicon/upload', function (Request $request, Response $response) use ($twig): Response {
        return (new ImpostazioniController($twig))->uploadFavicon($request, $response);
    });
    $app->post('/impostazioni/govpay/upload-cert', function (Request $request, Response $response) use ($twig): Response {
        return (new ImpostazioniController($twig))->uploadGovpayCert($request, $response);
    });
    $app->post('/impostazioni/govpay/upload-key', function (Request $request, Response $response) use ($twig): Response {
        return (new ImpostazioniController($twig))->uploadGovpayKey($request, $response);
    });
    $app->get('/impostazioni/iban/list', function (Request $request, Response $response) use ($twig): Response {
        return (new ImpostazioniController($twig))->ibanList($request, $response);
    });
    $app->post('/impostazioni/iban/save', function (Request $request, Response $response) use ($twig): Response {
        return (new ImpostazioniController($twig))->ibanSave($request, $response);
    });
    $app->post('/impostazioni/iban/toggle', function (Request $request, Response $response) use ($twig): Response {
        return (new ImpostazioniController($twig))->ibanToggle($request, $response);
    });
    $app->post('/impostazioni/ruoli/save', function (Request $request, Response $response) use ($twig): Response {
        return (new ImpostazioniController($twig))->ruoliSave($request, $response);
    });

    // Basic route
    $app->get('/', function (Request $request, Response $response) use ($twig): Response {
        $controller = new HomeController($twig);
        return $controller->index($request, $response);
    });

    // Guida rapida
    $app->get('/guida', function(Request $request, Response $response) use ($twig): Response {
        $controller = new HomeController($twig);
        return $controller->guida($request, $response);
    });

    // Dashboard AJAX: tipologie per periodo
    $app->get('/api/dashboard/tipologie', function(Request $request, Response $response) use ($twig): Response {
        $controller = new HomeController($twig);
        return $controller->apiTipologie($request, $response);
    });

    // Dashboard AJAX: statistiche complete
    $app->get('/api/dashboard/stats', function(Request $request, Response $response) use ($twig): Response {
        $controller = new HomeController($twig);
        return $controller->apiStats($request, $response);
    });

    // GovPay Status check per backoffice badge (AJAX)
    $app->get('/api/govpay/status', function(Request $request, Response $response): Response {
        $res = \App\Services\GovPayClientFactory::checkGovPayStatusCached(30);
        $response->getBody()->write(json_encode([
            'success' => true,
            'status'  => $res['online'] ? 'online' : 'offline',
            'error'   => $res['error'],
        ], JSON_UNESCAPED_UNICODE));
        return $response->withHeader('Content-Type', 'application/json');
    });

    // Statistiche
    $app->get('/statistiche', function(Request $request, Response $response) use ($twig): Response {
        $controller = new StatisticheController($twig);
        return $controller->index($request, $response);
    });

    // Report incassi per tassonomia (sezione Pagamenti)
    $app->get('/pagamenti/incassi-tassonomia', function(Request $request, Response $response) use ($twig): Response {
        $controller = new IncassiTassonomiaController($twig);
        return $controller->index($request, $response);
    });

    // Marche da bollo @e.bollo 2.0 (sezione Pagamenti)
    $app->get('/pagamenti/marche-bollo', function(Request $request, Response $response) use ($twig): Response {
        return (new MarcheBolloController($twig))->index($request, $response);
    });
    $app->post('/pagamenti/marche-bollo/{id:[0-9]+}/verifica', function(Request $request, Response $response, array $args) use ($twig): Response {
        return (new MarcheBolloController($twig))->verifica($request, $response, $args);
    });
    $app->get('/pagamenti/marche-bollo/{id:[0-9]+}/ricevuta', function(Request $request, Response $response, array $args) use ($twig): Response {
        return (new MarcheBolloController($twig))->ricevuta($request, $response, $args);
    });

    // Report ragioneria (sezione Pagamenti)
    $app->get('/pagamenti/report-ragioneria', function(Request $request, Response $response) use ($twig): Response {
        $controller = new ReportRagioneriaController($twig);
        return $controller->index($request, $response);
    });
    $app->post('/pagamenti/report-ragioneria/biz-reset-errors', function(Request $request, Response $response) use ($twig): Response {
        $controller = new ReportRagioneriaController($twig);
        return $controller->resetBizErrors($request, $response);
    });

    // Mapping pendenze esterne (Funzioni Avanzate)
    $app->get('/funzioni-avanzate/mapping-pendenze', function(Request $request, Response $response) use ($twig): Response {
        $controller = new MappingPendenzeController($twig);
        return $controller->index($request, $response);
    });
    $app->post('/funzioni-avanzate/mapping-pendenze/add', function(Request $request, Response $response) use ($twig): Response {
        $controller = new MappingPendenzeController($twig);
        return $controller->addRule($request, $response);
    });
    $app->post('/funzioni-avanzate/mapping-pendenze/delete', function(Request $request, Response $response, array $args) use ($twig): Response {
        $controller = new MappingPendenzeController($twig);
        return $controller->deleteRule($request, $response, $args);
    });
    $app->post('/funzioni-avanzate/mapping-pendenze/vocab/add', function(Request $request, Response $response) use ($twig): Response {
        $controller = new MappingPendenzeController($twig);
        return $controller->addVocabRule($request, $response);
    });
    $app->post('/funzioni-avanzate/mapping-pendenze/reset', function(Request $request, Response $response) use ($twig): Response {
        $controller = new MappingPendenzeController($twig);
        return $controller->resetMappings($request, $response);
    });

    $app->post('/funzioni-avanzate/mapping-pendenze/applica', function(Request $request, Response $response) use ($twig): Response {
        $controller = new MappingPendenzeController($twig);
        return $controller->applyMappings($request, $response);
    });

    $app->post('/funzioni-avanzate/mapping-pendenze/accorpa', function(Request $request, Response $response) use ($twig): Response {
        $controller = new MappingPendenzeController($twig);
        return $controller->accorpaRule($request, $response);
    });

    $app->post('/funzioni-avanzate/mapping-pendenze/disunisci', function(Request $request, Response $response) use ($twig): Response {
        $controller = new MappingPendenzeController($twig);
        return $controller->disunisciRule($request, $response);
    });
    $app->post('/funzioni-avanzate/mapping-pendenze/tipologie-custom/add', function(Request $request, Response $response) use ($twig): Response {
        $controller = new MappingPendenzeController($twig);
        return $controller->addCustomTipologia($request, $response);
    });
    $app->post('/funzioni-avanzate/mapping-pendenze/tipologie-custom/delete', function(Request $request, Response $response) use ($twig): Response {
        $controller = new MappingPendenzeController($twig);
        return $controller->deleteCustomTipologia($request, $response);
    });

    // Rendicontazione GovPay — vista Da confermare
    $app->get('/rendicontazione/da-confermare', function(Request $request, Response $response) use ($twig): Response {
        $controller = new \App\Controllers\RendicontazioneController($twig);
        return $controller->daConfermare($request, $response);
    });
    $app->post('/rendicontazione/conferma', function(Request $request, Response $response) use ($twig): Response {
        $controller = new \App\Controllers\RendicontazioneController($twig);
        return $controller->conferma($request, $response);
    });

    // Rendicontazione GovPay — righe ERRORE fuori finestra max_giorni_retry, ritentativo forzato (superadmin)
    $app->get('/rendicontazione/errori', function(Request $request, Response $response) use ($twig): Response {
        $controller = new \App\Controllers\RendicontazioneController($twig);
        return $controller->errori($request, $response);
    });
    $app->post('/rendicontazione/errori/{id}/forza', function(Request $request, Response $response, array $args) use ($twig): Response {
        $controller = new \App\Controllers\RendicontazioneController($twig);
        return $controller->forzaRiga($request, $response, $args);
    });

    // Rendicontazione GovPay — Impostazioni tab (settings + regole esterne CRUD)
    $app->get('/impostazioni/rendicontazione', function(Request $request, Response $response) use ($twig): Response {
        $controller = new \App\Controllers\RendicontazioneController($twig);
        return $controller->impostazioniTab($request, $response);
    });
    $app->post('/impostazioni/rendicontazione/salva', function(Request $request, Response $response) use ($twig): Response {
        $controller = new \App\Controllers\RendicontazioneController($twig);
        return $controller->salvaImpostazioni($request, $response);
    });
    $app->post('/impostazioni/rendicontazione/regole/add', function(Request $request, Response $response) use ($twig): Response {
        $controller = new \App\Controllers\RendicontazioneController($twig);
        return $controller->aggiungiRegolaEsterna($request, $response);
    });
    $app->post('/impostazioni/rendicontazione/regole/{id}/delete', function(Request $request, Response $response, array $args) use ($twig): Response {
        $controller = new \App\Controllers\RendicontazioneController($twig);
        return $controller->eliminaRegolaEsterna($request, $response, $args);
    });

    // Creazione pendenza: submit finale dal form conferma (bottone "Conferma e crea")
    $app->post('/pendenze', function (Request $request, Response $response) use ($twig): Response {
        $controller = new PendenzeController($twig);
        return $controller->create($request, $response);
    });

    $app->get('/pendenze/ricerca', function(Request $request, Response $response) use ($twig): Response {
        $controller = new PendenzeController($twig);
        return $controller->search($request, $response);
    });

    $app->get('/pendenze/inserimento', function(Request $request, Response $response) use ($twig): Response {
        $controller = new PendenzeController($twig);
        return $controller->showInsert($request, $response);
    });
    // Support POST back to inserimento so 'Modifica' from preview can resend params
    $app->post('/pendenze/inserimento', function(Request $request, Response $response) use ($twig): Response {
        $controller = new PendenzeController($twig);
        return $controller->showInsert($request, $response);
    });

    $app->get('/avviso-bollo', function(Request $request, Response $response) use ($twig): Response {
        $q = $request->getQueryParams();
        $iuv      = preg_replace('/\D/', '', trim((string)($q['iuv'] ?? '')));
        $ente     = preg_replace('/[^A-Za-z0-9]/', '', trim((string)($q['ente'] ?? '')));
        $importo  = max(0, (int)($q['importo'] ?? 0));
        $causale  = mb_substr(trim((string)($q['causale'] ?? '')), 0, 140);
        $cfDeb    = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', trim((string)($q['cf'] ?? ''))));
        $scadenza = trim((string)($q['scadenza'] ?? ''));
        if ($scadenza !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $scadenza)) {
            try { $scadenza = (new \DateTime($scadenza))->format('d/m/Y'); } catch (\Throwable $e) {}
        }
        $desc     = array_values(array_filter(array_map(
            static fn($d) => mb_substr(trim((string)$d), 0, 200),
            (array)($q['desc'] ?? [])
        ), static fn($d) => $d !== ''));
        if ($iuv === '' || $ente === '' || $importo <= 0) {
            $response->getBody()->write('Parametri mancanti');
            return $response->withStatus(400);
        }
        $qrString   = 'PAGOPA|002|' . $iuv . '|' . $ente . '|' . $importo;
        $importoEur = number_format($importo / 100, 2, ',', '.');
        return $twig->render($response, 'pagamenti/avviso-bollo.html.twig', compact(
            'iuv', 'ente', 'importo', 'importoEur', 'causale', 'cfDeb', 'scadenza', 'qrString', 'desc'
        ));
    });

    $app->get('/pendenze/nuova-bollo', function(Request $request, Response $response) use ($twig): Response {
        $controller = new PendenzeController($twig);
        return $controller->showNuovaBollo($request, $response);
    });
    $app->post('/pendenze/nuova-bollo', function(Request $request, Response $response) use ($twig): Response {
        $controller = new PendenzeController($twig);
        return $controller->showNuovaBollo($request, $response);
    });

    // Anteprima/preview prima della creazione pendenza
    $app->post('/pendenze/preview', function(Request $request, Response $response) use ($twig): Response {
        $controller = new PendenzeController($twig);
        return $controller->preview($request, $response);
    });

    // Rateizzazione: mostra form per generare le rate della pendenza
    $app->post('/pendenze/rateizza', function(Request $request, Response $response) use ($twig): Response {
        $controller = new PendenzeController($twig);
        return $controller->showRateizzazione($request, $response);
    });

    $app->post('/pendenze/create-rateizzazione', function(Request $request, Response $response) use ($twig): Response {
        $controller = new PendenzeController($twig);
        return $controller->createRateizzazione($request, $response);
    });

    $app->get('/pendenze/massivo/inserimento', function(Request $request, Response $response) use ($twig): Response {
        $controller = new \App\Controllers\MassivePendenzeController($twig);
        return $controller->index($request, $response);
    });

    // Massive pendenze extra routes
    $app->get('/pendenze/massivo/template-csv', function(Request $request, Response $response) use ($twig): Response {
        $controller = new \App\Controllers\MassivePendenzeController($twig);
        return $controller->templateCsv($request, $response);
    });
    $app->post('/pendenze/massivo/upload', function(Request $request, Response $response) use ($twig): Response {
        if (session_status() !== PHP_SESSION_ACTIVE) @session_start();
        $controller = new \App\Controllers\MassivePendenzeController($twig);
        return $controller->upload($request, $response);
    });
    $app->get('/pendenze/massivo/errori-csv', function(Request $request, Response $response) use ($twig): Response {
        $controller = new \App\Controllers\MassivePendenzeController($twig);
        return $controller->downloadErroriCsv($request, $response);
    });
    $app->post('/pendenze/massivo/conferma', function(Request $request, Response $response) use ($twig): Response {
        if (session_status() !== PHP_SESSION_ACTIVE) @session_start();
        $controller = new \App\Controllers\MassivePendenzeController($twig);
        return $controller->conferma($request, $response);
    });
    $app->get('/pendenze/massivo/dettaglio', function(Request $request, Response $response) use ($twig): Response {
        $controller = new \App\Controllers\MassivePendenzeController($twig);
        return $controller->dettaglio($request, $response);
    });

    $app->get('/pendenze/massivo/storico', function(Request $request, Response $response) use ($twig): Response {
        $controller = new \App\Controllers\MassivePendenzeController($twig);
        return $controller->storico($request, $response);
    });

    $app->post('/pendenze/massivo/{batchId}/pausa', function(Request $request, Response $response, array $args) use ($twig): Response {
        $controller = new \App\Controllers\MassivePendenzeController($twig);
        return $controller->azioneBatch($request, $response, $args['batchId'] ?? '', 'PAUSE');
    });

    $app->post('/pendenze/massivo/{batchId}/riprendi', function(Request $request, Response $response, array $args) use ($twig): Response {
        $controller = new \App\Controllers\MassivePendenzeController($twig);
        return $controller->azioneBatch($request, $response, $args['batchId'] ?? '', 'RESUME');
    });

    $app->post('/pendenze/massivo/{batchId}/elimina', function(Request $request, Response $response, array $args) use ($twig): Response {
        $controller = new \App\Controllers\MassivePendenzeController($twig);
        return $controller->azioneBatch($request, $response, $args['batchId'] ?? '', 'DELETE');
    });

    $app->post('/pendenze/massivo/{batchId}/annulla', function(Request $request, Response $response, array $args) use ($twig): Response {
        $controller = new \App\Controllers\MassivePendenzeController($twig);
        return $controller->azioneBatch($request, $response, $args['batchId'] ?? '', 'CANCEL');
    });

    // Export batch: tracciato CSV di output (sincrono) + ZIP avvisi PDF (job async)
    $app->get('/pendenze/massivo/{batchId}/tracciato', function(Request $request, Response $response, array $args) use ($twig): Response {
        return (new \App\Controllers\MassivePendenzeController($twig))->tracciato($request, $response, $args['batchId'] ?? '');
    });
    $app->post('/pendenze/massivo/{batchId}/export-avvisi', function(Request $request, Response $response, array $args) use ($twig): Response {
        if (session_status() !== PHP_SESSION_ACTIVE) @session_start();
        return (new \App\Controllers\MassivePendenzeController($twig))->avviaExportAvvisi($request, $response, $args['batchId'] ?? '');
    });
    $app->get('/pendenze/massivo/{batchId}/export-avvisi/stato', function(Request $request, Response $response, array $args) use ($twig): Response {
        return (new \App\Controllers\MassivePendenzeController($twig))->statoExportAvvisi($request, $response, $args['batchId'] ?? '');
    });
    $app->get('/pendenze/massivo/{batchId}/export-avvisi/download', function(Request $request, Response $response, array $args) use ($twig): Response {
        return (new \App\Controllers\MassivePendenzeController($twig))->downloadExportAvvisi($request, $response, $args['batchId'] ?? '');
    });

    $app->get('/pendenze/dettaglio/{idPendenza}', function(Request $request, Response $response, array $args) use ($twig): Response {
        $controller = new PendenzeController($twig);
        return $controller->showDetail($request, $response, $args);
    });

    $app->get('/pendenze/modifica/{idPendenza}', function(Request $request, Response $response, array $args) use ($twig): Response {
        $controller = new PendenzeController($twig);
        return $controller->showEdit($request, $response, $args);
    });

    $app->post('/pendenze/annulla/{idPendenza}', function(Request $request, Response $response, array $args) use ($twig): Response {
        $controller = new PendenzeController($twig);
        return $controller->annullaPendenza($request, $response, $args);
    });

    $app->post('/pendenze/riattiva/{idPendenza}', function(Request $request, Response $response, array $args) use ($twig): Response {
        $controller = new PendenzeController($twig);
        return $controller->riattivaPendenza($request, $response, $args);
    });

    $app->post('/pendenze/aggiorna/{idPendenza}', function(Request $request, Response $response, array $args) use ($twig): Response {
        $controller = new PendenzeController($twig);
        return $controller->aggiornaPendenza($request, $response, $args);
    });

    $app->post('/pendenze/notifiche/reinvia/{idPendenza}', function(Request $request, Response $response, array $args) use ($twig): Response {
        $controller = new PendenzeController($twig);
        return $controller->reinviaNotifica($request, $response, $args);
    });

    // Preview/print multi-rate document stored in session after createRateizzazione
    $app->get('/pendenze/multirata/preview', function(Request $request, Response $response) use ($twig): Response {
        // only in session
        if (session_status() !== PHP_SESSION_ACTIVE) @session_start();
        $doc = $_SESSION['multi_rate_document'] ?? null;
        if (!$doc) return $response->withStatus(404);
        return $twig->render($response, 'pendenze/multirata.html.twig', ['multi' => $doc]);
    });

    $app->get('/avvisi/{idDominio}/{numeroAvviso}', function(Request $request, Response $response, array $args) use ($twig): Response {
        $controller = new PendenzeController($twig);
        return $controller->downloadAvviso($request, $response, $args);
    });

    // Scarica il PDF che contiene uno o più avvisi raggruppati per documento
    // Support both GET (querystring) and POST (JSON) clients for requesting
    // the document that aggregates one or more avvisi. The frontend posts
    // JSON { numeriAvviso: [ ... ] } so we expose a POST route in addition
    // to the existing GET to keep compatibility with direct links.
    $app->get('/documenti/{numeroDocumento}/avvisi', function(Request $request, Response $response, array $args) use ($twig): Response {
        $controller = new PendenzeController($twig);
        return $controller->downloadAvvisiDocumento($request, $response, $args);
    });
    $app->post('/documenti/{numeroDocumento}/avvisi', function(Request $request, Response $response, array $args) use ($twig): Response {
        $controller = new PendenzeController($twig);
        return $controller->downloadAvvisiDocumento($request, $response, $args);
    });

    $app->get('/pendenze/rpp/{idDominio}/{iuv}/{ccp}/rt', function(Request $request, Response $response, array $args) use ($twig): Response {
        $controller = new PendenzeController($twig);
        return $controller->downloadRicevuta($request, $response, $args);
    });

    // Dominio - Logo proxy: scarica il logo del dominio dal Backoffice (o decodifica base64)
    $app->get('/domini/{idDominio}/logo', function(Request $request, Response $response, array $args) use ($twig): Response {
        $controller = new PendenzeController($twig);
        return $controller->downloadDominioLogo($request, $response, $args);
    });

    // Profile
    $app->get('/profile', function($request, $response) use ($twig) {
        $sessionUser = $_SESSION['user'] ?? null;
        if (!$sessionUser) {
            return $response->withHeader('Location', '/login')->withStatus(302);
        }
        $twig->getEnvironment()->addGlobal('current_user', $sessionUser);
        $userId = (int)($sessionUser['id'] ?? 0);
        $userRepo = new UserRepository();
        $profileUser = $userId > 0 ? $userRepo->findById($userId) : $sessionUser;
        $templateRepo = new PendenzaTemplateRepository();
        $userTemplates = $userId > 0 ? $templateRepo->getTemplatesForUser($userId) : [];
        $directTemplateIds = $userId > 0 ? $templateRepo->getDirectTemplateIdsForUser($userId) : [];
        $groupRepo = new UserGroupRepository();
        $groupTemplateIds = $userId > 0 ? $groupRepo->getTemplateIdsForUser($userId) : [];
        $idDominio = SettingsRepository::get('entity', 'id_dominio', '');
        $availableTemplates = $idDominio !== '' ? $templateRepo->findAllByDominio($idDominio) : [];
        $tipologiePendenze = $idDominio !== '' ? (new EntrateRepository())->listAbilitateByDominio($idDominio) : [];
        
        // Load default tipologia description
        $userDefaultTipologiaDesc = null;
        if (!empty($profileUser['default_id_entrata'])) {
            $entrateRepo = new EntrateRepository();
            $tipologia = $entrateRepo->findDetails($idDominio, $profileUser['default_id_entrata']);
            $userDefaultTipologiaDesc = $tipologia ? $tipologia['descrizione'] : null;
        }
        
        $tab = (string)($request->getQueryParams()['tab'] ?? 'info');
        if (!in_array($tab, ['info', 'password', 'templates'], true)) {
            $tab = 'info';
        }
        return $twig->render($response, 'profile.html.twig', [
            'profile_user'               => $profileUser,
            'user_templates'             => $userTemplates,
            'direct_template_ids'        => $directTemplateIds,
            'group_template_ids'         => $groupTemplateIds,
            'available_templates'        => $availableTemplates,
            'tipologie_pendenze'         => $tipologiePendenze,
            'user_default_tipologia_desc' => $userDefaultTipologiaDesc,
            'tab'                        => $tab,
            'flash_profile'              => null,
            'error_profile'              => null,
        ]);
    });

    $app->post('/profile/templates/preferences', function($request, $response) {
        $sessionUser = $_SESSION['user'] ?? null;
        if (!$sessionUser) {
            return $response->withHeader('Location', '/login')->withStatus(302);
        }

        $userId = (int)($sessionUser['id'] ?? 0);
        $templateRepo = new PendenzaTemplateRepository();
        $groupRepo = new UserGroupRepository();
        $groupTemplateIds = $groupRepo->getTemplateIdsForUser($userId);
        $requestedIds = array_map('intval', (array)(($request->getParsedBody() ?? [])['template_ids'] ?? []));
        $finalIds = array_values(array_unique(array_merge($requestedIds, $groupTemplateIds)));
        $templateRepo->setDirectAssignmentsForUser($userId, $finalIds);
        $_SESSION['flash'][] = ['type' => 'success', 'text' => 'Template personali aggiornati'];
        return $response->withHeader('Location', '/profile?tab=templates')->withStatus(302);
    });

    $app->post('/profile/preferences', function($request, $response) {
        $sessionUser = $_SESSION['user'] ?? null;
        if (!$sessionUser) {
            return $response->withHeader('Location', '/login')->withStatus(302);
        }
        $userId = (int)($sessionUser['id'] ?? 0);
        if ($userId > 0) {
            $data = (array)($request->getParsedBody() ?? []);
            $val = !empty($data['notifica_tutte_rendicontazioni']) ? 1 : 0;
            $userRepo = new \App\Auth\UserRepository();
            $userRepo->updateNotificationPreferences($userId, $val);
            
            // Refresh session
            $fresh = $userRepo->findById($userId);
            if ($fresh) {
                $_SESSION['user'] = [
                    'id' => $fresh['id'],
                    'email' => $fresh['email'],
                    'role' => $fresh['role'],
                    'first_name' => $fresh['first_name'] ?? '',
                    'last_name' => $fresh['last_name'] ?? '',
                    'is_disabled' => !empty($fresh['is_disabled']),
                    'notifica_tutte_rendicontazioni' => (int)($fresh['notifica_tutte_rendicontazioni'] ?? 0),
                ];
            }
            $_SESSION['flash'][] = ['type' => 'success', 'text' => 'Preferenze notifiche salvate'];
        }
        return $response->withHeader('Location', '/profile?tab=info')->withStatus(302);
    });

    $app->post('/profile/templates/create', function($request, $response) {
        $sessionUser = $_SESSION['user'] ?? null;
        if (!$sessionUser) {
            return $response->withHeader('Location', '/login')->withStatus(302);
        }

        $userId = (int)($sessionUser['id'] ?? 0);
        $data = (array)($request->getParsedBody() ?? []);
        $idDominio = SettingsRepository::get('entity', 'id_dominio', '');
        $titolo = trim((string)($data['titolo'] ?? ''));
        $idTipoPendenza = trim((string)($data['id_tipo_pendenza'] ?? ''));
        $causale = trim((string)($data['causale'] ?? ''));
        $importo = (float)($data['importo'] ?? 0);

        if ($idDominio === '' || $titolo === '' || $idTipoPendenza === '' || $causale === '') {
            $_SESSION['flash'][] = ['type' => 'danger', 'text' => 'Compila tutti i campi del template personale'];
            return $response->withHeader('Location', '/profile?tab=templates')->withStatus(302);
        }

        $templateRepo = new PendenzaTemplateRepository();
        $newId = $templateRepo->create([
            'id_dominio' => $idDominio,
            'titolo' => $titolo,
            'id_tipo_pendenza' => $idTipoPendenza,
            'causale' => $causale,
            'importo' => $importo,
        ]);

        $directIds = $templateRepo->getDirectTemplateIdsForUser($userId);
        $directIds[] = $newId;
        $templateRepo->setDirectAssignmentsForUser($userId, array_values(array_unique($directIds)));
        $_SESSION['flash'][] = ['type' => 'success', 'text' => 'Template personale creato'];
        return $response->withHeader('Location', '/profile?tab=templates')->withStatus(302);
    });

    // Profile - cambio password
    $app->post('/profile/change-password', function($request, $response) use ($twig) {
        $sessionUser = $_SESSION['user'] ?? null;
        if (!$sessionUser) {
            return $response->withHeader('Location', '/login')->withStatus(302);
        }
        $twig->getEnvironment()->addGlobal('current_user', $sessionUser);
        $userId = (int)($sessionUser['id'] ?? 0);
        $userRepo = new UserRepository();
        $profileUser = $userRepo->findById($userId);
        $templateRepo = new PendenzaTemplateRepository();
        $userTemplates = $templateRepo->getTemplatesForUser($userId);

        $data            = (array)($request->getParsedBody() ?? []);
        $currentPassword = $data['current_password'] ?? '';
        $newPassword     = $data['new_password'] ?? '';
        $confirmPassword = $data['new_password_confirm'] ?? '';

        $renderError = function(string $msg) use ($twig, $response, $profileUser, $userTemplates): Response {
            return $twig->render($response, 'profile.html.twig', [
                'profile_user'   => $profileUser,
                'user_templates' => $userTemplates,
                'tab'            => 'password',
                'flash_profile'  => null,
                'error_profile'  => $msg,
            ]);
        };

        if ($currentPassword === '' || $newPassword === '' || $confirmPassword === '') {
            return $renderError('Tutti i campi sono obbligatori.');
        }
        if (!$userRepo->verifyPassword($currentPassword, $profileUser['password_hash'] ?? '')) {
            return $renderError('La password attuale non è corretta.');
        }
        if (strlen($newPassword) < 8) {
            return $renderError('La nuova password deve essere di almeno 8 caratteri.');
        }
        if ($newPassword !== $confirmPassword) {
            return $renderError('La nuova password e la conferma non coincidono.');
        }

        $userRepo->updatePasswordById($userId, $newPassword);
        $newSessionToken = bin2hex(random_bytes(32));
        $userRepo->updateSessionToken($userId, $newSessionToken);
        $_SESSION['session_token'] = $newSessionToken;
        $_SESSION['flash'][] = ['type' => 'success', 'text' => 'Password aggiornata con successo.'];
        return $response->withHeader('Location', '/profile?tab=password')->withStatus(302);
    });


    // Aggiungi/aggiorna operatore - solo superadmin
    $app->post('/configurazione/operatori/add', function($request, $response) use ($twig) {
        $controller = new ConfigurazioneController($twig);
        return $controller->addOperatore($request, $response);
    });

    // Abilita/disabilita operatore - solo superadmin
    $app->post('/configurazione/operatori/{principal}/abilitato', function($request, $response, $args) use ($twig) {
        $controller = new ConfigurazioneController($twig);
        return $controller->toggleOperatoreAbilitato($request, $response, $args);
    });

    // Aggiorna dati dominio (Backoffice addDominio) - solo superadmin
    $app->post('/configurazione/dominio', function($request, $response) use ($twig) {
        $controller = new ConfigurazioneController($twig);
        return $controller->updateDominio($request, $response);
    });

    // Tipologie di pagamento esterne - crea
    $app->post('/configurazione/tipologie-esterne', function($request, $response) use ($twig) {
        $controller = new ConfigurazioneController($twig);
        return $controller->createExternalPaymentType($request, $response);
    });

    // Tipologie di pagamento esterne - elimina
    $app->post('/configurazione/tipologie-esterne/{id}/delete', function($request, $response, $args) use ($twig) {
        $controller = new ConfigurazioneController($twig);
        return $controller->deleteExternalPaymentType($request, $response, $args);
    });

    // Tipologie di pagamento esterne - aggiorna
    $app->post('/configurazione/tipologie-esterne/{id}/update', function($request, $response, $args) use ($twig) {
        $controller = new ConfigurazioneController($twig);
        return $controller->updateExternalPaymentType($request, $response, $args);
    });

    // Endpoint per override locale tipologie (solo superadmin)
    $app->post('/configurazione/tipologie/{idEntrata}/override', function($request, $response, $args) use ($twig) {
        $controller = new ConfigurazioneController($twig);
        return $controller->overrideTipologia($request, $response, $args);
    });

    // Endpoint per salvare l'URL esterna di una tipologia (solo superadmin)
    $app->post('/configurazione/tipologie/{idEntrata}/url', function($request, $response, $args) use ($twig) {
        $controller = new ConfigurazioneController($twig);
        return $controller->updateTipologiaUrl($request, $response, $args);
    });

    // Endpoint per aggiornare la descrizione locale della tipologia (solo superadmin)
    $app->post('/configurazione/tipologie/{idEntrata}/descrizione', function($request, $response, $args) use ($twig) {
        $controller = new ConfigurazioneController($twig);
        return $controller->updateTipologiaDescrizione($request, $response, $args);
    });

    // Ripristina la descrizione originale di GovPay (cancella descrizione_locale)
    $app->post('/configurazione/tipologie/{idEntrata}/descrizione/restore', function($request, $response, $args) use ($twig) {
        $controller = new ConfigurazioneController($twig);
        return $controller->restoreTipologiaDescrizione($request, $response, $args);
    });

    // Endpoint per aggiornare la descrizione estesa (locale) della tipologia (solo superadmin)
    $app->post('/configurazione/tipologie/{idEntrata}/descrizione-estesa', function($request, $response, $args) use ($twig) {
        $controller = new ConfigurazioneController($twig);
        return $controller->updateTipologiaDescrizioneEstesa($request, $response, $args);
    });

    // Ripristina/cancella la descrizione estesa (set NULL)
    $app->post('/configurazione/tipologie/{idEntrata}/descrizione-estesa/restore', function($request, $response, $args) use ($twig) {
        $controller = new ConfigurazioneController($twig);
        return $controller->restoreTipologiaDescrizioneEstesa($request, $response, $args);
    });

    // Copia descrizioni estese vuote dalla tassonomia PagoPA (DESCRIZIONE TIPO SERVIZIO)
    $app->post('/configurazione/tipologie/descrizione-estesa/copia-da-tassonomia', function($request, $response) use ($twig) {
        $controller = new ConfigurazioneController($twig);
        return $controller->copyTipologieDescrizioneEstesaFromTassonomie($request, $response);
    });

    // Pendenza Templates (CRUD)
    $app->post('/configurazione/templates/add', function($request, $response) use ($twig) {
        $controller = new ConfigurazioneController($twig);
        return $controller->addPendenzaTemplate($request, $response);
    });
    $app->post('/configurazione/templates/{id}/update', function($request, $response, $args) use ($twig) {
        $controller = new ConfigurazioneController($twig);
        return $controller->updatePendenzaTemplate($request, $response, $args);
    });
    $app->post('/configurazione/templates/{id}/delete', function($request, $response, $args) use ($twig) {
        $controller = new ConfigurazioneController($twig);
        return $controller->deletePendenzaTemplate($request, $response, $args);
    });
    $app->post('/configurazione/templates/{id}/assign-users', function($request, $response, $args) use ($twig) {
        $controller = new ConfigurazioneController($twig);
        return $controller->assignUsersToPendenzaTemplate($request, $response, $args);
    });
    $app->post('/configurazione/templates/{id}/assign-groups', function($request, $response, $args) use ($twig) {
        $controller = new ConfigurazioneController($twig);
        return $controller->assignGroupsToPendenzaTemplate($request, $response, $args);
    });

    // Gruppi Utenti (CRUD)
    $app->post('/configurazione/gruppi/add', function($request, $response) use ($twig) {
        $controller = new ConfigurazioneController($twig);
        return $controller->addUserGroup($request, $response);
    });
    $app->post('/configurazione/gruppi/{id}/update', function($request, $response, $args) use ($twig) {
        $controller = new ConfigurazioneController($twig);
        return $controller->updateUserGroup($request, $response, $args);
    });
    $app->post('/configurazione/gruppi/{id}/delete', function($request, $response, $args) use ($twig) {
        $controller = new ConfigurazioneController($twig);
        return $controller->deleteUserGroup($request, $response, $args);
    });
    $app->post('/configurazione/gruppi/{id}/set-members', function($request, $response, $args) use ($twig) {
        $controller = new ConfigurazioneController($twig);
        return $controller->setGroupMembers($request, $response, $args);
    });
    $app->post('/configurazione/gruppi/{id}/set-tipologie', function($request, $response, $args) use ($twig) {
        $controller = new ConfigurazioneController($twig);
        return $controller->setGroupTipologie($request, $response, $args);
    });
    $app->post('/configurazione/gruppi/{id}/set-templates', function($request, $response, $args) use ($twig) {
        $controller = new ConfigurazioneController($twig);
        return $controller->setGroupTemplates($request, $response, $args);
    });
    $app->post('/configurazione/gruppi/{id}/set-rendicontazione', function($request, $response, $args) use ($twig) {
        $controller = new ConfigurazioneController($twig);
        return $controller->setGroupRendicontazione($request, $response, $args);
    });

    // Endpoint per attivare/disattivare la tipologia direttamente su GovPay (solo superadmin)
    $app->post('/configurazione/tipologie/{idEntrata}/govpay', function($request, $response, $args) use ($twig) {
        $controller = new ConfigurazioneController($twig);
        return $controller->updateTipologiaGovpay($request, $response, $args);
    });

    // Endpoint reset: cancella URL esterna e, se GovPay è attivo, riallinea lo stato locale a GovPay (override=null)

    $app->post('/configurazione/tipologie/{idEntrata}/reset', function($request, $response, $args) use ($twig) {
        $controller = new ConfigurazioneController($twig);
        return $controller->resetTipologia($request, $response, $args);
    });

    // App IO Services - CRUD
    $app->post('/configurazione/io-services', function($request, $response) use ($twig) {
        $controller = new ConfigurazioneController($twig);
        return $controller->createIoService($request, $response);
    });

    $app->post('/configurazione/io-services/{id}/update', function($request, $response, $args) use ($twig) {
        $controller = new ConfigurazioneController($twig);
        return $controller->updateIoService($request, $response, $args);
    });

    $app->post('/configurazione/io-services/{id}/delete', function($request, $response, $args) use ($twig) {
        $controller = new ConfigurazioneController($twig);
        return $controller->deleteIoService($request, $response, $args);
    });

    $app->post('/configurazione/io-services/{id}/set-default', function($request, $response, $args) use ($twig) {
        $controller = new ConfigurazioneController($twig);
        return $controller->setDefaultIoService($request, $response, $args);
    });

    // Associa servizio IO a tipologia (singola)
    $app->post('/configurazione/tipologie/{idEntrata}/io-service', function($request, $response, $args) use ($twig) {
        $controller = new ConfigurazioneController($twig);
        return $controller->setTipologiaIoService($request, $response, $args);
    });

    // Salva tutti i parametri di una tipologia in un colpo solo (descrizione, descr. estesa, servizio IO, URL esterna)
    $app->post('/configurazione/tipologie/{idEntrata}/save', function($request, $response, $args) use ($twig) {
        $controller = new ConfigurazioneController($twig);
        return $controller->saveTipologia($request, $response, $args);
    });

    // Salvataggio massivo associazioni tipologie <-> servizi IO (mantenuto per retrocompatibilità)
    $app->post('/configurazione/tipologie/io-service/bulk-save', function($request, $response) use ($twig) {
        $controller = new ConfigurazioneController($twig);
        return $controller->bulkSetTipologieIoService($request, $response);
    });

    // Backup configurazione JSON (export diretto / import da file)
    $app->post('/configurazione/backup/export', function ($request, $response) use ($twig) {
        $controller = new ConfigurazioneController($twig);
        return $controller->exportBackup($request, $response);
    });
    $app->post('/configurazione/backup/import', function ($request, $response) use ($twig) {
        $controller = new ConfigurazioneController($twig);
        return $controller->importBackup($request, $response);
    });

    // Backup di sistema (logica locale nel backoffice)
    $app->post('/backup/sistema/crea', function ($request, $response) {
        return (new BackupController())->systemBackupCreate($request, $response);
    });

    $app->get('/backup/sistema/lista', function ($request, $response) {
        return (new BackupController())->systemBackupList($request, $response);
    });

    $app->get('/backup/sistema/download', function ($request, $response) {
        return (new BackupController())->systemBackupDownload($request, $response);
    });

    $app->post('/backup/sistema/elimina', function ($request, $response) {
        return (new BackupController())->systemBackupDelete($request, $response);
    });

    $app->post('/backup/sistema/ripristina', function ($request, $response) {
        return (new BackupController())->systemBackupRestore($request, $response);
    });

    $app->post('/backup/sistema/ripristina/chunk', function ($request, $response) {
        return (new BackupController())->systemBackupRestoreChunk($request, $response);
    });

    $app->post('/backup/sistema/ripristina/avvia', function ($request, $response) {
        return (new BackupController())->systemBackupRestoreAvvia($request, $response);
    });

    $app->get('/backup/sistema/ripristina/status', function ($request, $response) {
        return (new BackupController())->systemBackupRestoreStatus($request, $response);
    });

    $app->get('/users/new', function($request, $response) use ($twig) {
        if (isset($_SESSION['user'])) {
            $twig->getEnvironment()->addGlobal('current_user', $_SESSION['user']);
        }
        return $twig->render($response, 'users/new.html.twig');
    });

    $app->post('/users/new', function($request, $response) use ($twig) {
        $controller = new UsersController();
        $resOrReq = $controller->create($request, $response, []);
        if ($resOrReq instanceof Response) {
            return $resOrReq; // redirect già pronto (flash impostato nel controller)
        }
        $error = $resOrReq->getAttribute('error');
        if ($error) {
            if (isset($_SESSION['user'])) {
                $twig->getEnvironment()->addGlobal('current_user', $_SESSION['user']);
            }
            return $twig->render($response, 'users/new.html.twig', ['error' => $error]);
        }
        // fallback: torna alla lista
        return $response->withHeader('Location', '/users')->withStatus(302);
    });

    $app->get('/users/{id}/edit', function($request, $response, $args) use ($twig) {
        $controller = new UsersController();
        $req = $controller->edit($request, $response, $args);
        $editUser = $req->getAttribute('edit_user');
        if (isset($_SESSION['user'])) {
            $twig->getEnvironment()->addGlobal('current_user', $_SESSION['user']);
        }
        
        $idDominio = SettingsRepository::get('entity', 'id_dominio', '');
        $allTipologie = [];
        $userTipologie = [];
        $allGroups = [];
        $userGroupIds = [];
        if ($editUser) {
            try {
                $groupRepo = new \App\Database\UserGroupRepository();
                $allGroups = $groupRepo->listAll();
                $userId = (int)($editUser['id'] ?? 0);
                if ($userId > 0 && $idDominio) {
                    $entrateRepo = new \App\Database\EntrateRepository();
                    $allTipologie = $entrateRepo->listAbilitateByDominio($idDominio);
                    $userTipologie = $entrateRepo->getEnabledTipologieForUser($userId, $idDominio);
                    $userGroupIds = $groupRepo->getMemberGroupIds($userId);
                }
            } catch (\Throwable $e) {}
        }

        return $twig->render($response, 'users/edit.html.twig', [
            'edit_user'        => $editUser,
            'all_tipologie'    => $allTipologie,
            'user_tipologie_ids' => $userTipologie,
            'all_groups'       => $allGroups,
            'user_group_ids'   => $userGroupIds,
            'id_dominio'       => $idDominio,
        ]);
    });

    $app->post('/users/{id}/edit', function($request, $response, $args) use ($twig) {
        $controller = new UsersController();
        $resOrReq = $controller->update($request, $response, $args);
        if ($resOrReq instanceof Response) {
            return $resOrReq; // redirect già pronto (flash impostato nel controller)
        }
        $error = $resOrReq->getAttribute('error');
        if ($error) {
            $editUser = $resOrReq->getAttribute('edit_user');
            if (isset($_SESSION['user'])) {
                $twig->getEnvironment()->addGlobal('current_user', $_SESSION['user']);
            }
            
            $idDominio = SettingsRepository::get('entity', 'id_dominio', '');
            $allTipologie = [];
            $userTipologie = [];
            $allGroups = [];
            $userGroupIds = [];
            if ($editUser) {
                try {
                    $groupRepo = new \App\Database\UserGroupRepository();
                    $allGroups = $groupRepo->listAll();
                    $userId = (int)($editUser['id'] ?? 0);
                    if ($userId > 0 && $idDominio) {
                        $entrateRepo = new \App\Database\EntrateRepository();
                        $allTipologie = $entrateRepo->listAbilitateByDominio($idDominio);
                        $userTipologie = $entrateRepo->getEnabledTipologieForUser($userId, $idDominio);
                        $userGroupIds = $groupRepo->getMemberGroupIds($userId);
                    }
                } catch (\Throwable $e) {}
            }

            return $twig->render($response, 'users/edit.html.twig', [
                'error'            => $error,
                'edit_user'        => $editUser,
                'all_tipologie'    => $allTipologie,
                'user_tipologie_ids' => $userTipologie,
                'all_groups'       => $allGroups,
                'user_group_ids'   => $userGroupIds,
                'id_dominio'       => $idDominio,
            ]);
        }
        
        // Successo: salvare la tipologia default e il filtro tipologie
        $userId = (int)($args['id'] ?? 0);
        $idDominio = SettingsRepository::get('entity', 'id_dominio', '');
        $data = (array)($request->getParsedBody() ?? []);
        $defaultTipologia = $data['default_id_entrata'] ?? null;
        $tipologieIds = (array)($data['enabled_tipologie'] ?? []);
        
        try {
            $userRepo = new \App\Auth\UserRepository();
            if (!empty($defaultTipologia)) {
                $userRepo->setDefaultTipologia($userId, (string)$defaultTipologia);
            } else {
                $userRepo->setDefaultTipologia($userId, null);
            }
            
            if ($idDominio) {
                $entrateRepo = new \App\Database\EntrateRepository();
                $entrateRepo->setEnabledTipologieForUser($userId, $idDominio, $tipologieIds);
            }

            $groupIds = (array)($data['group_ids'] ?? []);
            (new \App\Database\UserGroupRepository())->setGroupsForUser($userId, $groupIds);
        } catch (\Throwable $e) {
            // Log ma prosegui (non è critico)
        }

        $_SESSION['flash'][] = ['type' => 'success', 'text' => 'Utente aggiornato'];
        return $response->withHeader('Location', '/impostazioni?tab=utenti')->withStatus(302);
    });

    $app->post('/users/{id}/disable', function($request, $response, $args) {
        $controller = new UsersController();
        return $controller->disable($request, $response, $args);
    });

    $app->post('/users/{id}/enable', function($request, $response, $args) {
        $controller = new UsersController();
        return $controller->enable($request, $response, $args);
    });
    $app->post('/users/{id}/send-reset-password', function($request, $response, $args) {
        $controller = new UsersController();
        return $controller->sendPasswordResetLink($request, $response, $args);
    });
    // Login routes
    $app->get('/login', function($request, $response) use ($twig) {
        if (isset($_SESSION['user'])) {
            return $response->withHeader('Location', '/')->withStatus(302);
        }
        return $twig->render($response, 'login.html.twig', [
            'error' => null,
            'last_email' => ''
        ]);
    });

    $app->post('/login', function($request, $response) use ($twig) {
        $data = (array)($request->getParsedBody() ?? []);
        $email = trim($data['email'] ?? '');
        $password = $data['password'] ?? '';

        // Rate limit checks
        $ip = \App\Security\RateLimiter::getClientIp();
        $ipKey = 'login_ip:' . $ip;
        $emailKey = 'login_email:' . strtolower($email);

        // Limit to 10 attempts per 15 minutes per IP
        if (!\App\Security\RateLimiter::check($ipKey, 10, 900)) {
            return $twig->render($response, 'login.html.twig', [
                'error' => 'Troppi tentativi di accesso da questo indirizzo IP. Riprova tra 15 minuti.',
                'last_email' => $email,
            ]);
        }

        // Limit to 5 attempts per 15 minutes per email address
        if ($email !== '' && !\App\Security\RateLimiter::check($emailKey, 5, 900)) {
            return $twig->render($response, 'login.html.twig', [
                'error' => 'Troppi tentativi di accesso per questo account. Riprova tra 15 minuti.',
                'last_email' => $email,
            ]);
        }

        $repo = new UserRepository();
        $user = $email !== '' ? $repo->findByEmail($email) : null;
        if ($user && $repo->verifyPassword($password, $user['password_hash'])) {
            if (!empty($user['is_disabled'])) {
                return $twig->render($response, 'login.html.twig', [
                    'error' => 'Account disabilitato: contatta un amministratore',
                    'last_email' => $email,
                ]);
            }
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_regenerate_id(true);
            }
            // Login riuscito: azzera i contatori, il limite vale solo per tentativi falliti
            // (altrimenti 5 accessi corretti in 15 min bloccano l'account).
            \App\Security\RateLimiter::reset($emailKey);
            \App\Security\RateLimiter::reset($ipKey);
            $repo->updateLastLoginAt((int)$user['id']);
            $user = $repo->findById((int)$user['id']) ?? $user;
            $sessionToken = bin2hex(random_bytes(32));
            $repo->updateSessionToken((int)$user['id'], $sessionToken);
            // Set session user (include name fields for templates)
            $_SESSION['user'] = [
                'id' => $user['id'],
                'email' => $user['email'],
                'role' => $user['role'],
                'first_name' => $user['first_name'] ?? '',
                'last_name' => $user['last_name'] ?? '',
                'is_disabled' => !empty($user['is_disabled']),
                'notifica_tutte_rendicontazioni' => (int)($user['notifica_tutte_rendicontazioni'] ?? 0),
            ];
            $_SESSION['session_token'] = $sessionToken;
            $_SESSION['flash'][] = ['type' => 'success', 'text' => 'Accesso effettuato'];
            
            $redirectTo = '/';
            if (isset($_SESSION['redirect_to'])) {
                $redirectTo = $_SESSION['redirect_to'];
                unset($_SESSION['redirect_to']);
            }
            return $response->withHeader('Location', $redirectTo)->withStatus(302);
        }
        return $twig->render($response, 'login.html.twig', [
            'error' => 'Credenziali non valide',
            'last_email' => $email,
        ]);
    });

    $app->get('/logout', function($request, $response) {
        // ReleaseSessionLockMiddleware chiude la sessione sulle GET: riaprirla, altrimenti
        // unset/flash/regenerate sotto non vengono salvati.
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        // Mantieni la sessione per mostrare il flash dopo il redirect
        $_SESSION['flash'][] = ['type' => 'info', 'text' => 'Sei stato disconnesso'];
        if (isset($_SESSION['user']['id'])) {
            $repo = new UserRepository();
            $repo->updateSessionToken((int)$_SESSION['user']['id'], null);
        }
        unset($_SESSION['user']);
        unset($_SESSION['session_token']);
        // Rigenera l'ID di sessione per sicurezza
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
        return $response->withHeader('Location', '/login')->withStatus(302);
    });

    // Password reset (route pubbliche)
    $app->get('/password-dimenticata', function($request, $response) use ($twig) {
        $controller = new \App\Controllers\PasswordResetController($twig);
        return $controller->showForgot($request, $response);
    });
    $app->post('/password-dimenticata', function($request, $response) use ($twig) {
        $controller = new \App\Controllers\PasswordResetController($twig);
        return $controller->sendReset($request, $response);
    });
    $app->get('/reset-password', function($request, $response) use ($twig) {
        $controller = new \App\Controllers\PasswordResetController($twig);
        return $controller->showReset($request, $response);
    });
    $app->post('/reset-password', function($request, $response) use ($twig) {
        $controller = new \App\Controllers\PasswordResetController($twig);
        return $controller->doReset($request, $response);
    });

    $displayErrorDetails = \App\Config\SettingsRepository::get('app', 'debug', 'false') === 'true';
    // Espone un flag globale a Twig per consentire controlli condizionali lato template
    $twig->getEnvironment()->addGlobal('app_debug', $displayErrorDetails);
    // Token CSRF dei POST di controllo lavori (Cron, Services Hub, riprova massive, report TEFA)
    $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
        'job_csrf_token',
        static fn(): string => \App\Security\JobControlCsrf::token()
    ));
    if ($displayErrorDetails) {
        $app->get('/_test-error', function() {
            throw new \RuntimeException('Errore di test intenzionale');
        });
    }

    // Error handling personalizzato per 404
    $appDebugRaw = getenv('APP_DEBUG');
    $displayErrorDetails = \App\Config\SettingsRepository::get('app', 'debug', 'false') === 'true'
        || ($appDebugRaw !== false && in_array(strtolower((string)$appDebugRaw), ['1','true','yes','on'], true));
    $errorMiddleware = $app->addErrorMiddleware($displayErrorDetails, true, true);
    $errorMiddleware->setErrorHandler(HttpNotFoundException::class, function (
        Request $request,
        Throwable $exception,
        bool $displayErrorDetails,
        bool $logErrors,
        bool $logErrorDetails
    ) use ($twig) : Response {
        // Captura su Sentry solo per sessioni operatore loggate: 404 anonimi (bot/scan)
        // sono rumore, un 404 con sessione attiva e' regressione reale (link/form rotto).
        if (session_status() === PHP_SESSION_ACTIVE && isset($_SESSION['user'])) {
            \Sentry\captureException($exception);
        }
        $response = new \Slim\Psr7\Response();
        return $twig->render($response->withStatus(200), 'errors/404.html.twig', [
            'path' => $request->getUri()->getPath()
        ]);
    });

    // Handler generico 500
    $errorMiddleware->setDefaultErrorHandler(function (
        Request $request,
        Throwable $exception,
        bool $displayErrorDetails,
        bool $logErrors,
        bool $logErrorDetails
    ) use ($twig) : Response {
        // Log esteso per diagnosi (sempre) - evita leak in output se non in debug
        error_log('[APP ERROR] ' . $exception::class . ': ' . $exception->getMessage() . " in " . $exception->getFile() . ':' . $exception->getLine());
        \Sentry\captureException($exception);
        foreach ($exception->getTrace() as $i => $t) {
            if ($i > 15) { break; }
            $fn = ($t['class'] ?? '') . ($t['type'] ?? '') . ($t['function'] ?? '');
            error_log("  #$i $fn (" . ($t['file'] ?? '?') . ':' . ($t['line'] ?? '?') . ")");
        }
        $status = $exception instanceof HttpInternalServerErrorException ? 500 : 500;
        $response = new \Slim\Psr7\Response();
        return $twig->render($response->withStatus(200), 'errors/500.html.twig', [
            'exception' => $exception,
            'displayErrorDetails' => $displayErrorDetails,
        ]);
    });

    // Rotta diagnostica per verificare i template caricabili (solo in debug)
    if ($displayErrorDetails) {
        $app->get('/_diag/templates', function($request, $response) use ($twig) {
            $candidates = [
                'base.html.twig',
                'pendenze.html.twig',
                'home.html.twig',
                'partials/header.html.twig',
                'partials/footer.html.twig',
                'errors/404.html.twig',
                'errors/500.html.twig'
            ];
            $loader = $twig->getLoader();
            $rows = [];
            foreach ($candidates as $tpl) {
                $ok = 'missing';
                try { if ($loader->exists($tpl)) { $ok = 'ok'; } } catch (\Throwable $e) { $ok = 'error:' . $e->getMessage(); }
                $rows[] = [$tpl, $ok];
            }
            $body = "<h1>Template Diagnostic</h1><table border='1' cellpadding='4'><tr><th>Template</th><th>Status</th></tr>";
            foreach ($rows as [$t,$s]) { $body .= "<tr><td>" . htmlspecialchars($t) . "</td><td>" . htmlspecialchars($s) . "</td></tr>"; }
            $body .= '</table>';
            $response->getBody()->write($body);
            return $response;
        });

        // Simple session diagnostic (only in debug)
        $app->get('/_diag/session', function($request, $response) {
            $sess = session_status() === PHP_SESSION_ACTIVE ? ($_SESSION ?? []) : null;
            $payload = [
                'session_active' => session_status() === PHP_SESSION_ACTIVE,
                'session' => $sess,
                'current_user' => $sess['user'] ?? null,
            ];
            $response->getBody()->write('<pre>' . htmlspecialchars(print_r($payload, true)) . '</pre>');
            return $response;
        });

        // Debug helper: login as seeded superadmin (only in debug)
        $app->get('/_diag/login-as-admin', function($request, $response) {
            try {
                $repo = new UserRepository();
                $user = $repo->findByEmail('admin@example.com');
                if (!$user) {
                    $response->getBody()->write('Admin user not found');
                    return $response->withStatus(404);
                }
                // Ensure session active
                if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }
                $_SESSION['user'] = [
                    'id' => $user['id'],
                    'email' => $user['email'],
                    'role' => $user['role'],
                    'first_name' => $user['first_name'] ?? '',
                    'last_name' => $user['last_name'] ?? '',
                    'notifica_tutte_rendicontazioni' => (int)($user['notifica_tutte_rendicontazioni'] ?? 0),
                ];
                $response->getBody()->write('<p>Logged in as admin. <a href="/">Go to home</a></p>');
                return $response;
            } catch (\Throwable $e) {
                $response->getBody()->write('Error: ' . htmlspecialchars($e->getMessage()));
                return $response->withStatus(500);
            }
        });

        // Rotta di debug: elenca le ricevute disponibili per {idDominio}/{iuv}
        $app->get('/_diag/ricevute/{idDominio}/{iuv}', function($request, $response, $args) {
            $idDominio = $args['idDominio'] ?? '';
            $iuv = $args['iuv'] ?? '';
            if ($idDominio === '' || $iuv === '') {
                $response->getBody()->write('Parametri mancanti');
                return $response->withStatus(400);
            }

            $pagamentiUrl = SettingsRepository::get('govpay', 'pagamenti_url', '');
            if (empty($pagamentiUrl)) {
                $response->getBody()->write('GOVPAY_PAGAMENTI_URL non impostata');
                return $response->withStatus(500);
            }

            try {
                $username = SettingsRepository::get('govpay', 'user', '');
                $password = SettingsRepository::get('govpay', 'password', '');
                $guzzleOptions = [
                    'headers' => ['Accept' => 'application/json']
                ];
                $authMethod = SettingsRepository::get('govpay', 'authentication_method', '');
                if (in_array(strtolower($authMethod), ['ssl', 'sslheader'], true)) {
                    $cert    = SettingsRepository::get('govpay', 'tls_cert_path', '');
                    $key     = SettingsRepository::get('govpay', 'tls_key_path', '');
                    $keyPass = SettingsRepository::get('govpay', 'tls_key_password');
                    if (!empty($cert) && !empty($key)) {
                        $guzzleOptions['cert'] = $cert;
                        $guzzleOptions['ssl_key'] = $keyPass ? [$key, $keyPass] : $key;
                    } else {
                        $response->getBody()->write('mTLS abilitato ma tls_cert_path/tls_key_path non impostati');
                        return $response->withStatus(500);
                    }
                }
                if ($username !== '' && $password !== '') {
                    $guzzleOptions['auth'] = [$username, $password];
                }

                $http = new \GuzzleHttp\Client($guzzleOptions);
                $url = rtrim($pagamentiUrl, '/') . '/ricevute/' . rawurlencode($idDominio) . '/' . rawurlencode($iuv);
                $resp = $http->request('GET', $url, ['query' => ['esito' => 'ESEGUITO']]);
                $json = (string)$resp->getBody();
                $response = $response->withHeader('Content-Type', 'application/json');
                $response->getBody()->write($json);
                return $response;
            } catch (\GuzzleHttp\Exception\ClientException $ce) {
                $code = $ce->getResponse()->getStatusCode();
                $response->getBody()->write('Errore client diag ricevute: ' . $ce->getMessage());
                return $response->withStatus($code ?: 500);
            } catch (\Throwable $e) {
                $response->getBody()->write('Errore diag ricevute: ' . $e->getMessage());
                return $response->withStatus(500);
            }
        });
    }

    // Pagamenti - Ricerca Flussi (utenti autenticati)

    $app->get('/pagamenti/ricerca-flussi', function($request, $response) use ($twig) {
        $controller = new FlussiController($twig);
        return $controller->search($request, $response);
    });

    $app->get('/pagamenti/ricerca-flussi/dettaglio/{idFlusso}', function($request, $response, $args) use ($twig) {
        $controller = new FlussiController($twig);
        return $controller->detail($request, $response, $args);
    });

    $app->post('/pagamenti/ricerca-flussi/dettaglio/{idFlusso}/regolarizza', function($request, $response, $args) use ($twig) {
        $controller = new FlussiController($twig);
        return $controller->regularize($request, $response, $args);
    });

    // Funzioni Avanzate: Cron / Servizi
    $app->get('/funzioni-avanzate/cron', function (Request $request, Response $response) use ($twig): Response {
        return (new CronController($twig))->index($request, $response);
    });
    $app->post('/funzioni-avanzate/cron/{job}/run', function (Request $request, Response $response, array $args) use ($twig): Response {
        return (new CronController($twig))->run($request, $response, $args);
    });
    $app->post('/funzioni-avanzate/cron/set-scan-date', function (Request $request, Response $response, array $args) use ($twig): Response {
        return (new CronController($twig))->setScanDate($request, $response);
    });
    $app->post('/funzioni-avanzate/cron/reset-range', function (Request $request, Response $response, array $args) use ($twig): Response {
        return (new CronController($twig))->resetDateRange($request, $response);
    });
    $app->post('/funzioni-avanzate/cron/ragioneria/rescan', function (Request $request, Response $response) use ($twig): Response {
        return (new CronController($twig))->forceRescan($request, $response);
    });
    $app->post('/funzioni-avanzate/cron/{job}/enabled', function (Request $request, Response $response, array $args) use ($twig): Response {
        return (new CronController($twig))->setEnabled($request, $response, $args);
    });
    // Compatibilita': vecchio "Ferma" = pausa (enabled=0)
    $app->post('/funzioni-avanzate/cron/{job}/stop', function (Request $request, Response $response, array $args) use ($twig): Response {
        return (new CronController($twig))->stop($request, $response, $args);
    });
    $app->post('/funzioni-avanzate/cron/pendenze-massive/{rowId:[0-9]+}/retry', function (Request $request, Response $response, array $args) use ($twig): Response {
        return (new CronController($twig))->retryMassiveRow($request, $response, $args);
    });
    $app->get('/funzioni-avanzate/cron/{job}/log', function (Request $request, Response $response, array $args) use ($twig): Response {
        return (new CronController($twig))->log($request, $response, $args);
    });

    // Report TEFA (Ragioneria)
    $app->get('/pagamenti/report-tefa', function($request, $response) use ($twig): Response {
        return (new ReportTefaController($twig))->index($request, $response);
    });
    $app->post('/pagamenti/report-tefa/scan', function($request, $response) use ($twig): Response {
        return (new ReportTefaController($twig))->scan($request, $response);
    });
    $app->get('/pagamenti/report-tefa/status', function($request, $response) use ($twig): Response {
        return (new ReportTefaController($twig))->status($request, $response);
    });
    $app->post('/pagamenti/report-tefa/retry-errors', function($request, $response) use ($twig): Response {
        return (new ReportTefaController($twig))->retryErrors($request, $response);
    });
    $app->post('/pagamenti/report-tefa/retry-skipped', function($request, $response) use ($twig): Response {
        return (new ReportTefaController($twig))->retrySkipped($request, $response);
    });
    $app->post('/pagamenti/report-tefa/fix-dates', function($request, $response) use ($twig): Response {
        return (new ReportTefaController($twig))->fixDates($request, $response);
    });
    $app->post('/pagamenti/report-tefa/stop', function($request, $response) use ($twig): Response {
        return (new ReportTefaController($twig))->stop($request, $response);
    });
    $app->post('/pagamenti/report-tefa/biz-scan', function($request, $response) use ($twig): Response {
        return (new ReportTefaController($twig))->bizScan($request, $response);
    });
    $app->post('/pagamenti/report-tefa/biz-stop', function($request, $response) use ($twig): Response {
        return (new ReportTefaController($twig))->bizStop($request, $response);
    });
    $app->get('/pagamenti/report-tefa/biz-status', function($request, $response) use ($twig): Response {
        return (new ReportTefaController($twig))->bizStatus($request, $response);
    });
    $app->post('/pagamenti/report-tefa/anomaly/{id}/accept', function($request, $response, $args) use ($twig): Response {
        return (new ReportTefaController($twig))->anomalyAccept($request, $response, $args);
    });
    $app->post('/pagamenti/report-tefa/anomaly/{id}/skip', function($request, $response, $args) use ($twig): Response {
        return (new ReportTefaController($twig))->anomalySkip($request, $response, $args);
    });

    // AJAX: fetch single Biz Events receipt on-demand
    $app->get('/api/biz-event', function($request, $response) use ($twig) {
        $controller = new FlussiController($twig);
        return $controller->fetchBizEvent($request, $response);
    });

};
