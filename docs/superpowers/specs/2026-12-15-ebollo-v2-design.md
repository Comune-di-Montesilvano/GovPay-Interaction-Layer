# @e.bollo 2.0 (pagopa-mbd-service v2) — design

Data: 2026-12-15 · Branch: `feat/ebollo-v2`

## Problema

Marca da Bollo Telematica oggi (modalità `legacy`): il frontoffice crea una pendenza GovPay con voci
`tipoBollo=01` + `hashDocumento` + `provinciaResidenza`, poi checkout pagoPA. Con GovPay 3.7.9 e
stazione `91022630676_01` su primitive v1 il Nodo invia `paGetPayment` (v1) e GovPay risponde:

```
PAA_SEMANTICA — Il versamento contiene una marca da bollo telematica, non ammessa per pagamenti ad iniziativa psp.
```

Quindi ogni pagamento "attivato presso PSP" (Checkout, app bancarie, PSP fisici) fallisce; funzionano
solo i percorsi a iniziativa ente. Non correggibile da GIL senza upgrade GovPay + stazione V2.

Alternativa: @e.bollo 2.0 (`pagopa-mbd-service` v2) — la posizione debitoria la crea pagoPA, GovPay
non è coinvolto. La modalità `v2` esiste in GIL ma non ha mai funzionato: il payload è in formato v1.

Spec di riferimento: `pagopa/pagopa-api` develop, `openapi/e_bollo_20_v2.json` (info.version 1.3.2,
aggiunta 2026-10-05). Server `https://{api.platform.pagopa.it|api.uat.platform.pagopa.it}/pagopa-mbd-service/v2`,
auth `Ocp-Apim-Subscription-Key`.

- `POST /organizations/{organization-fiscal-code}/mbd` (`createMbdV2`)
  - body `CreateMbdRequestV2`: `paymentNotices` (minItems=1, **maxItems=1**) di
    `PaymentNoticeV2 {amount:int64 centesimi, debtor:{email, fullName, uniqueIdentifier?:{type:F|G, value}}, documentHash, province}`
    (tutti required tranne `uniqueIdentifier`), `returnUrls {successUrl, cancelUrl, errorUrl, waitingUrl}` (tutti required).
  - 200 `{checkoutRedirectUrl, mbdDownloadLink, nav}`; 400 ProblemJson; 500 `{errorUrl}`; 401/403/429 senza body.
- `GET /organizations/{organization-fiscal-code}/noticeNumbers/{nav}/mbd` (`getPaymentReceiptsV2`)
  - 200 `{content: [base64...]}`; 404 ProblemJson (non ancora pagata/inesistente).
- Nessun campo scadenza, nessun endpoint di stato o annullamento.

### Differenze col codice attuale (bug v2)

| | attuale | v2 |
|---|---|---|
| pagatore | `firstName`,`lastName`,`fiscalCode`,`email` piatti | `debtor{email,fullName,uniqueIdentifier{type,value}}` |
| `documentHash` | opzionale (scartato se ≠ 44 char) | required |
| `returnUrls` | senza `waitingUrl` | `waitingUrl` required |
| `idCIService` | inviato | assente |
| base URL suggerito | `.../pagopa-mbd-service/v1` | `.../v2` |
| risposta | solo `checkoutRedirectUrl` | anche `nav`, `mbdDownloadLink` (ignorati → ricevuta irrecuperabile) |
| v2 | parte da pendenza GovPay già creata | posizione creata da pagoPA → pendenza GovPay doppione mai pagabile |

## Decisioni (utente, 2026-12-15)

1. v2 = **1 documento per pagamento** (API maxItems=1). Form bollo in v2 accetta un solo documento.
2. Tracciamento in **nuova tabella DB** `ebollo_richieste` (backoffice), frontoffice via API sidecar.
3. Stato pagamento: verifica **al ritorno dal checkout + lavoro worker** `ebollo` periodico.
4. Scadenza: non supportata dall'API. Solo scadenza locale di comodo (`pagopa.ebollo_giorni_validita`, default 15):
   dopo N giorni `SCADUTA`, il worker smette di verificare. Il NAV resta pagabile lato pagoPA → se pagato dopo,
   verifica on-demand (esito/area personale/backoffice) lo riporta a `PAGATA`.
5. Modalità `legacy` invariata (pendenza GovPay, fino a 5 documenti).

## Design

### Flusso v2

1. `POST /pagamento-bollo` (frontoffice) con `ebollo_mode=v2`: validazione esistente (CF/PIVA, nome, email,
   provincia, privacy) + esattamente 1 documento; hash = `base64(sha256(file || titolo|cf|entropy))` come oggi
   (`frontoffice_build_bollo_voci`). Rate limit per IP come `/pagamento-avviso`.
2. Frontoffice → `POST /api/frontoffice/ebollo/richieste` (Bearer MASTER_TOKEN) con dati pagatore, titolo, hash,
   provincia, base URL frontoffice. Il backoffice:
   - genera `public_token` = 32 byte random hex (64 char), inserisce riga `CREATA`;
   - costruisce returnUrls `{fo}/bollo/esito?t=<token>&r=ok|waiting|cancel|error`;
   - chiama `createMbdV2` (`EbolloV2Client`), con fallback subscription key primaria→secondaria su 401/403 come oggi;
   - 200 → salva `nav`, `stato=IN_ATTESA`, ritorna `{checkoutRedirectUrl, token}`;
   - errore → `stato=ERRORE`, `errore` = status + `title` ProblemJson (mai body intero/PII), jsonError.
3. Frontoffice redirect 302 a `checkoutRedirectUrl` (validato: https, host `*.pagopa.it`).
4. Ritorno `GET /bollo/esito?t=..&r=..` → `POST /api/frontoffice/ebollo/richieste/{token}/verifica`
   → backoffice `getPaymentReceiptsV2`: 200 → `PAGATA`, `ricevuta`, `pagata_at`; 404 → invariato;
   altro errore → invariato + log. Pagina esito: stato (pagata / in attesa / annullata / errore), bottone ricevuta.
   `r` serve solo per il messaggio: lo stato vero viene sempre dalla verifica.
5. Ricevuta: `GET /api/frontoffice/ebollo/richieste/{token}/ricevuta` → stream `content[0]` decodificato,
   `Content-Type` da sniff (`<?xml`/`<` → `application/xml`, `%PDF` → `application/pdf`, altrimenti octet-stream).
   Frontoffice `GET /bollo/ricevuta?t=..` via `frontoffice_backoffice_api_stream`.

### Lavoro worker `ebollo`

- `EbolloVerificaJob implements PeriodicJob, CountsRemaining`, batch 50, 1 s tra chiamate.
- Seleziona `stato='IN_ATTESA' AND (ultimo_controllo_at IS NULL OR ultimo_controllo_at < NOW() - 15 min)`.
- Righe `IN_ATTESA` con `created_at < NOW() - giorni_validita` → `SCADUTA` (bulk UPDATE, prima del batch).
- Righe `CREATA` più vecchie di 1 h (crash tra INSERT e risposta API) → `ERRORE` "creazione non completata".
- Config assente (`ebollo_mode≠v2` o base URL/key mancanti) → `IdleJob`.
- Registrazione: `JobCatalog::NAMES`, `JobControl::VISIBLE`, `CronController::JOBS` (label "@e.bollo: verifica pagamenti"),
  suite Sentry `cron-ebollo`, test catalogo/suite aggiornati. Processo figlio in più (10 figli).

### Dati: migrazione `039_ebollo_richieste.sql`

```sql
CREATE TABLE IF NOT EXISTS ebollo_richieste (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  public_token CHAR(64) NOT NULL,
  id_dominio VARCHAR(35) NOT NULL,
  nav VARCHAR(18) NULL,
  tipo_soggetto CHAR(1) NOT NULL,
  cf_debitore VARCHAR(35) NOT NULL,
  nominativo VARCHAR(140) NOT NULL,
  email VARCHAR(255) NOT NULL,
  documento_titolo VARCHAR(200) NOT NULL,
  document_hash VARCHAR(64) NOT NULL,
  provincia CHAR(2) NOT NULL,
  importo_cent INT UNSIGNED NOT NULL,
  stato ENUM('CREATA','IN_ATTESA','PAGATA','SCADUTA','ERRORE') NOT NULL DEFAULT 'CREATA',
  errore VARCHAR(255) NULL,
  ricevuta MEDIUMBLOB NULL,
  pagata_at DATETIME NULL,
  ultimo_controllo_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_token (public_token),
  UNIQUE KEY uq_nav (id_dominio, nav),
  KEY idx_stato (stato, ultimo_controllo_at),
  KEY idx_cf (cf_debitore, created_at)
);
```

`EbolloRichiesteRepository` (PDO, pattern `TefaRepository`). Importo fisso 1600 (16,00 €).

### Codice

- `App\Services\Ebollo\EbolloV2Payload` — funzione pura: dati → body `CreateMbdRequestV2`; valida
  (provincia 2 lettere, hash base64 di 32 byte, email, importo > 0, URL https) → `InvalidArgumentException`.
- `App\Services\Ebollo\EbolloV2Client` — Guzzle (timeout 20/10, no redirect, `http_errors` false), `create()` e
  `receipt()`; ritorna value object con status/title; mai log di body/PII. Base URL normalizzato: accetta valore
  con o senza `/v2`.
- `FrontofficeApiController`: `ebolloCreaRichiesta`, `ebolloVerifica`, `ebolloRicevuta`, `ebolloRichiestePerCf`
  (area personale). Vecchio `bolloEbolloCheckout` (v1) rimosso: in v2 il frontoffice non lo usa più e la modalità
  `legacy` non lo chiama.
- Frontoffice: `/pagamento-bollo` ramo v2, `/bollo/esito`, `/bollo/ricevuta`; `frontoffice_resolve_bollo_checkout_url`
  non usa più il ramo v2 (una pendenza GovPay bollo esistente segue GovPay checkout/pagoPA come in legacy).
  Template `pagamenti/bollo-esito.html.twig`; `bollo.html.twig` con un solo documento quando `ebollo_v2`.
  Area personale (`profile.html.twig`): sezione "Marche da bollo" (solo utente loggato, per il suo CF).
- Backoffice: pagina `/pagamenti/marche-bollo` (lista, filtri stato/CF, verifica manuale, download ricevuta),
  link sidebar. Impostazioni @e.bollo: placeholder `/v2`, campo `ebollo_giorni_validita`, `idCIService` mostrato
  solo in legacy.

### Sicurezza

- `public_token` 256 bit random = capability per esito/ricevuta (stessa logica dei link firmati). Il frontoffice
  non accetta id numerici.
- Area personale: solo richieste con `cf_debitore` = CF dell'utente OIDC loggato (controllo nel backoffice,
  CF passato dal frontoffice dalla sessione).
- Nuove route `/api/frontoffice/ebollo/*` già coperte da allowlist CSRF `/api/frontoffice/*`; route backoffice
  `/pagamenti/marche-bollo/*` POST con CSRF globale.
- Log/Sentry: solo token troncato, nav, status, title. Mai CF/email/body.
- Redirect checkout solo verso https `*.pagopa.it`.

### Test

- `EbolloV2PayloadTest` (shape esatto contro spec, validazioni, F/G).
- `EbolloV2ClientTest` (Guzzle MockHandler: 200, 400 ProblemJson, 500 `{errorUrl}`, 401→key secondaria, receipt 200/404, URL con/senza `/v2`).
- `EbolloRichiesteRepositoryTest` (gruppo `db`): stati, scadenza, CREATA orfane, unicità token.
- `EbolloVerificaJobTest`: PAGATA/404/errore/scadenza, IdleJob senza config.
- Catalogo/suite/supervisore aggiornati.

### Fuori scope

- Upgrade GovPay / stazione V2.
- Rendicontazione: il pagamento v2 arriva nei flussi come IUV non-GovPay → pipeline Biz/L1/L2 esistente; nessun
  aggancio automatico a `ebollo_richieste` (eventuale lavoro futuro).
- Pendenze bollo create dal backoffice (operatore) restano legacy.

## Modifiche dopo revisione (design + sicurezza, 2026-12-15)

Prevalgono sulle sezioni sopra in caso di conflitto.

### Bug esistenti scoperti
- `pagopa.ebollo_enabled` non è mai salvabile (nessun form/plainKey) → `frontoffice_start_ebollo_checkout` torna
  sempre 503 in v2: seconda causa del "non ha mai funzionato". Gate nuovo = `ebollo_mode=v2` + config completa
  verificata dal backoffice; `PAGOPA_EBOLLO_ENABLED` rimosso da `getFrontofficeConfig`.
- `testEBollo` crea una posizione reale (v1) con `CURLOPT_SSL_VERIFYPEER=false` e riporta "raggiungibile" su 400.
  Riscritto come `GET .../noticeNumbers/000000000000000000/mbd`: 404 = key valida, 401/403 = key errata; TLS verificato.

### Abuso / creazione anonima
- Rate limit su POST `/pagamento-bollo` v2: per IP (3/10 min), per CF (5/giorno), tetto globale giornaliero
  `pagopa.ebollo_max_giornaliere` (default 200) ricontrollato nel backoffice (COUNT righe del giorno). Fail-closed:
  errore del rate limiter = rifiuto.
- POST/Redirect/Get: il POST crea e risponde 302 al checkout; reload non ricrea.
- Timeout backoffice verso mbd: connect 5 s + 15 s (sotto i 30 s del frontoffice); `ConnectException`/`TransferException`
  catturate → riga `ERRORE`.

### Token
- `public_token` 64 hex solo nell'URL di ritorno; DB salva `public_token_hash = sha256(token)` (lookup per hash).
- Frontoffice → backoffice: token nel body JSON (`POST /api/frontoffice/ebollo/verifica|ricevuta`), mai nel path.
- Formato `^[a-f0-9]{64}$` verificato prima di ogni query; chiavi `t`/`token` aggiunte allo scrub Sentry.
- Validità link pubblico: `created_at` + validità + 90 giorni; dopo solo area personale/backoffice.
- `/bollo/*`: `Cache-Control: no-store`, `Referrer-Policy: no-referrer`; rate limit per IP su esito/ricevuta;
  `r` whitelist `ok|waiting|cancel|error`, mai riflesso.

### Redirect e URL
- Check redirect: `parse_url`, scheme `https`, nessun user/pass, porta assente/443, host `pagopa.it` o suffisso
  `.pagopa.it`, raw URL senza caratteri di controllo/backslash. In backoffice e frontoffice. Mai seguire `errorUrl`
  del 500: pagina esito locale in errore.
- returnUrls costruite dal backoffice dal setting URL pubblico frontoffice, mai dal payload sidecar né da Host.
- Base URL mbd: validato al salvataggio e all'uso, host in {`api.platform.pagopa.it`, `api.uat.platform.pagopa.it`}.
  Niente fallback su `checkout_subscription_key` (solo primaria → secondaria, anche per `receipt()`).

### Ricevuta
- `base64_decode(..., true)`, rifiuto se false, cap 5 MB.
- Sempre `Content-Disposition: attachment; filename="marca-bollo-<nav>.<xml|pdf|bin>"` (nome da NAV validato),
  `X-Content-Type-Options: nosniff`, `Content-Security-Policy: sandbox; default-src 'none'`. Content-Type in
  allowlist (pdf/xml/octet-stream). Lo stream frontoffice forza attachment per non-PDF.
- Se `PAGATA` si serve il blob da DB, nessuna chiamata remota.

### Verifica stato
- Backoff per età riga nel lavoro: ogni 15 min nelle prime 2 h, poi ogni ora fino a 48 h, poi ogni 6 h fino a scadenza.
  429 → stop batch. Gestione 400/401/403/500 anche su `receipt()`.
- Verifiche on-demand (esito, area personale, backoffice) saltano la chiamata se `ultimo_controllo_at` < 60 s.
- UPDATE condizionali: `PAGATA` solo da `IN_ATTESA|SCADUTA|ERRORE con nav`; `SCADUTA` solo da `IN_ATTESA`.
- `IdleJob` solo se base URL/key mancanti (non su `ebollo_mode≠v2`: i NAV già creati vanno verificati comunque).
- Lavoro `ebollo` abilitato di default: `INSERT IGNORE INTO gil_jobs` nella migrazione 039.
- `ebollo_richieste` NON in `WorkerKernel::REQUIRED_TABLES`: tabella assente → solo il lavoro `ebollo` in errore.

### Privacy
- Retention nel lavoro `ebollo` (una volta al giorno): dopo `pagopa.ebollo_retention_mesi` (default 24) azzera
  `email`, `nominativo`, `ricevuta`.
- Area personale: solo `documento_titolo`, `stato`, `nav`, date, link ricevuta; mai email/nominativo. CF normalizzato
  come `OidcUserMapper::normalizeFiscalNumber`; colonna `cf_sessione` (CF utente loggato che ha creato, nullable) per
  marcare "creata senza login". Sezione in `/pendenze` (non `profile.html.twig`), link dal profilo.
- `errore`: solo status + `title` (test).
- File caricato: solo hash, mai salvato/loggato; cap 10 MB.

### Altro
- Migrazione con `ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci`.
- Settings nuovi in plainKeys `saveApiEsterne` + ricerca impostazioni: `ebollo_giorni_validita`,
  `ebollo_max_giornaliere`, `ebollo_retention_mesi`. `idCIService` solo in legacy.
- Rimozione percorso v1: route `web.php` `/bollo/ebollo-checkout`, `bolloEbolloCheckout`,
  `frontoffice_is_ebollo_v2_enabled`, `frontoffice_start_ebollo_checkout`, ramo v2 di `frontoffice_resolve_bollo_checkout_url`.
- Ramo v2 di `/pagamento-bollo` salta lookup tipologia BOLLOT e anno riferimento.
- i18n: nuove stringhe in tutti i 5 `frontoffice/locales/*.json`.
- Test da aggiornare: `JobRunnerTest` (suite map), `JobControlTest`, `LazyJobTest`, `WorkerSupervisorTest`.
- CLAUDE.md: endpoint sidecar, priorità checkout bollo, tabella lavori, "9 figli" → 10.
- Le pendenze bollo create da operatore in backoffice (GovPay) continuano a fallire con `PAA_SEMANTICA` su
  pagamenti avviati dal PSP: fuori scope, da segnalare in UI.

## Rischi / da verificare in collaudo

- `province` nella spec è "Organization province" (provincia dell'ente), non del debitore: chiedere a pagoPA.
- `documentHash` senza file: deciso (utente, 2026-12-15) `base64(sha256(titolo|timestamp µs|8 byte random))`,
  univoco per richiesta. Con file allegato: hash del contenuto del file (due richieste con lo stesso file = stesso hash).
- Esempio `checkoutRedirectUrl` in dev con host `pagopa.it.it`: il check host lo rifiuta (solo dev).

- Formato `content[]` ricevuta (XML marca? PDF?) → sniff MIME.
- Abilitazione CF Comune al prodotto `mbd` v2 e subscription key dedicata.
- Comportamento `waitingUrl` (pagamento in corso) e tempi di disponibilità della ricevuta.
