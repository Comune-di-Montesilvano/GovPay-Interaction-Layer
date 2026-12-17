# CLAUDE.md

Guida per Claude Code (claude.ai/code) su questo repository.

# GovPay Interaction Layer (GIL)

Piattaforma containerizzata per pagamenti pagoPA, sviluppata per Comune di Montesilvano. Integra GovPay, pagoPA Checkout, App IO, autenticazione OIDC esterna (opzionale).

## Architettura

Multi-container Docker. Container principali:

| Container | Service | Stack | Scopo |
|---|---|---|---|
| `gil-backoffice` | `backoffice` | PHP 8.6 + Slim 4 + Apache | Interfaccia operatori: pendenze, rendicontazione, ricevute. **Con il worker (stessa immagine), unico a chiamare GovPay/pagoPA API.** |
| (`<progetto>-worker-1`) | `worker` | PHP 8.6 CLI (immagine backoffice) | Lavori periodici (ex demoni cron): supervisore + un processo PHP per lavoro (in parallelo), Symfony Scheduler + Messenger su MariaDB. UN SOLO container worker. Vedi "Lavori periodici (worker)". |
| `gil-frontoffice` | `frontoffice` | PHP 8.6 + Apache | Portale cittadino (sidecar del backoffice). Non chiama GovPay/pagoPA direttamente: usa API interne backoffice via MASTER_TOKEN. |
| `gil-db` | `db` | MariaDB 11 | DB del backoffice (RW) e del worker. Frontoffice **nessun accesso** (nessuna credenziale DB, vincolo in `tests/Architecture/FrontofficeNoDatabaseTest.php`). |

Le chiamate interne tra servizi usano Bearer token (`MASTER_TOKEN`). Segreti sensibili cifrati in DB con `APP_ENCRYPTION_KEY` (esattamente 32 caratteri — `Crypto::getKey()` lancia eccezione se < 32).

### Architettura sidecar frontoffice

Il frontoffice è un **sidecar** del backoffice: non ha credenziali GovPay né pagoPA, non chiama le loro API. Ogni operazione passa attraverso endpoint dedicati esposti dal backoffice sotto `/api/frontoffice/*`.

```
Cittadino → frontoffice
               ↓  Bearer MASTER_TOKEN
           backoffice /api/frontoffice/*
               ↓  Basic Auth / mTLS
           GovPay API  |  pagoPA CheckoutEC
```

**Endpoint sidecar backoffice** (`FrontofficeApiController`):
- `GET  /api/frontoffice/tipologie` — tipologie pendenze + esterne da DB
- `GET  /api/frontoffice/pendenza-templates` — template pendenze da DB
- `GET  /api/frontoffice/pendenze` — lista pendenze per CF (paginata)
- `GET  /api/frontoffice/pendenze/avviso/{idDominio}/{numeroAvviso}` — pendenza per avviso
- `GET  /api/frontoffice/pendenze/{idA2A}/{idPendenza}` — dettaglio pendenza
- `GET  /api/frontoffice/pendenze/{idA2A}/{idPendenza}/transazioni` — transazioni
- `POST /api/frontoffice/pendenze` — crea pendenza (risolve voci/iuv_prefix da DB)
- `POST /api/frontoffice/carrello/checkout` — avvia checkout pagoPA, ritorna Location
- `GET  /api/frontoffice/pendenze/{idPendenza}/ricevuta` — stream PDF ricevuta (risolve IUV+CCP internamente via buildReceiptPathLookup)
- `GET  /api/frontoffice/ricevuta/{idDominio}/{iuv}/{ccp}` — stream PDF ricevuta (parametri espliciti, usato da /link/ricevuta)
- `GET  /api/frontoffice/avviso/{idDominio}/{numeroAvviso}` — stream PDF avviso
- `GET  /api/frontoffice/documento/{numeroDocumento}/avvisi` — stream PDF documento
- `POST /api/frontoffice/rate-limit/check` — verifica/consuma rate limit bucket
- `POST /api/frontoffice/ebollo/richieste|stato|ricevuta|elenco` — marca da bollo @e.bollo 2.0 (vedi sotto); token del link pubblico sempre nel body, mai nel path

**Helpers frontoffice** (`frontoffice/public/index.php`):
- `frontoffice_backoffice_api(method, path, data)` — chiamata JSON al backoffice
- `frontoffice_backoffice_api_stream(path)` — streaming binario (PDF) dal backoffice

**Pattern errori sidecar**: sempre HTTP 200 con `{success: false, message, error_status}` + header `X-App-Error-Status`. Consistente con pattern esistente backoffice.

## Comandi principali

```bash
# Avvio sviluppo locale
cp .env.example .env   # configura solo le variabili di bootstrap
docker compose up -d --build

# Produzione (immagini pre-built da GHCR)
docker compose pull && docker compose up -d

# Esegui test PHP
docker compose -f docker-compose.yml -f docker-compose.ci.yml up --build --abort-on-container-exit

# Lavori periodici (ex demoni cron_*.php): container `worker` (gil:worker), sempre attivo, nessun
# docker exec. Abilita/pausa, esegui ora, log: Backoffice → Funzioni avanzate → Cron / Servizi.
docker compose logs -f worker

# Accesso DB diretto — backoffice user NON funziona da localhost dentro il container
docker exec gil-db mariadb -uroot -p"$DB_ROOT_PASSWORD" govpay -e "SELECT ..."

# Path assoluti Linux (/var/www/html/...) passati a docker exec/docker cp in git-bash vengono
# riscritti (es. in C:/Program Files/Git/var/www/html/...) e il comando fallisce silenziosamente
# ("No such file"/"Could not open input file") — sempre MSYS_NO_PATHCONV=1 davanti al comando,
# non solo per composer.

# composer NON è nell'immagine runtime (gira solo a build time, stage vendor_builder): ogni modifica a
# dipendenze richiede rebuild immagine; docker-setup.sh esce con errore se vendor/ manca.
# composer non è un binario locale in questo ambiente — usa sempre via Docker
MSYS_NO_PATHCONV=1 docker run --rm -v "$(pwd):/app" -w //app composer:2 install --prefer-dist --no-progress
# Path repos (govpay-clients/, pagopa-clients/) fanno mirroring in vendor/, non symlink:
# dopo aver editato i sorgenti generati, "composer install" da solo dice "Nothing to install"
# — serve `rm -rf vendor/<vendor>` prima per forzare il re-mirror.

# Audit sicurezza dipendenze (girato anche in CI, bloccante su ci.yml)
MSYS_NO_PATHCONV=1 docker run --rm -v "$(pwd):/app" -w //app composer:2 audit --no-dev

# Worktree su Windows: path corto + longpaths ("Filename too long" altrimenti), poi COPIA di vendor
# (mai junction: l'autoloader risolverebbe App\ sul checkout principale, test sul codice sbagliato)
git -c core.longpaths=true worktree add ../gil-wt-<nome> -b <branch> origin/main && cp -r vendor ../gil-wt-<nome>/
```

## Struttura directory

```
app/            Librerie PHP condivise (Config, Database, Security, Services)
backoffice/     Applicazione backoffice (src/, templates/, public/)
frontoffice/    Applicazione frontoffice (locales/, templates/, public/)
docker/db/      Dockerfile MariaDB + schema iniziale
migrations/     Migrazioni SQL
scripts/        Script batch/cron PHP
govpay-clients/ Client API GovPay generati
pagopa-clients/ Client API pagoPA generati
ssl/            Certificati TLS server
certificate/    Certificati mTLS client GovPay
```

## Configurazione

### Bootstrap (`.env`)

Solo variabili necessarie all'avvio. Template: `.env.example`.

Obbligatorie prima del primo avvio:

```bash
DB_ROOT_PASSWORD, BACKOFFICE_DB_PASSWORD
APP_ENCRYPTION_KEY           # esattamente 32 caratteri
MASTER_TOKEN                 # token Bearer interno
FRONTOFFICE_LINK_SIGNING_KEY # chiave firma link pubblici (esadecimale 64 caratteri)

openssl rand -hex 24   # MASTER_TOKEN
openssl rand -hex 16   # APP_ENCRYPTION_KEY
openssl rand -hex 32   # FRONTOFFICE_LINK_SIGNING_KEY

SENTRY_DSN                   # opzionale — vuoto = error tracking disattivo
SENTRY_ENVIRONMENT           # opzionale — tag ambiente/istanza per GlitchTip, default "production"
FRONTOFFICE_CONFIG_CACHE_TTL # opzionale, default 300 — secondi di cache della config che il frontoffice legge dal backoffice (0 = nessuna cache, usato dall'e2e); config incompleta (ID_DOMINIO vuoto) mai in cache
VERIFY_IMAGES                # opzionale, default true (dalla 1.12.1) — servizio verify-images (cosign) blocca l'avvio se le 3 immagini di APP_VERSION non sono firmate; host: ghcr.io, tuf-repo-cdn.sigstore.dev, rekor.sigstore.dev; messaggio distingue rete/firma; false solo per emergenza. Generatori .env di test (test-db action, smoke-stack.sh, e2e/run.sh) scrivono false (digest non taggati); compose-compat verifica davvero (SMOKE_VERIFY_IMAGES=true, SMOKE_APP_VERSION=release)
```

**Hardening compose (Fase 6 baseline)**: i 6 segreti sopra sono `${VAR:?...}` in `docker-compose.yml` — vuoti/assenti → compose rifiuta di partire (anche `up db`: interpola tutto il file; per questo il `.env` generato in `ci.yml` e quello di `scripts/smoke-stack.sh` li contengono tutti). Nuovo segreto obbligatorio → aggiornarlo in entrambi. Voce `environment` in forma lista con `:?msg` contenente `": "` va tra virgolette, altrimenti YAML la legge come mappa ("unexpected type map"). Tutti i servizi `no-new-privileges` + `cap_drop: ALL`. **Runtime hardening (Fase 8)**: backoffice/frontoffice/worker girano come `www-data` (immagine `USER www-data` + `user:` nel compose), nessun `cap_add`, `read_only: true` con tmpfs `mode=1777` (mai `uid=33,gid=33`: Podman (ambienti Portainer su Podman) rifiuta il deploy con "unknown mount option", Docker li accetta: il compose deve restare compatibile anche con Podman) (`/tmp` = sessioni/upload/backup temporanei/cert self-signed, `/var/run/apache2`, `/var/lock/apache2`, `storage/logs`, `storage/tmp`); Apache resta su :80 grazie a `sysctls: net.ipv4.ip_unprivileged_port_start: 80` (mai togliere: l'host di prod non ha il default 0 di Docker Desktop). Nessun chown/cp a runtime in `docker-setup.sh` (frontoffice/public copiato a build time, marker first-run in `/var/www/cache`): nuovi path scritti a runtime → tmpfs o volume nel compose, altrimenti "Read-only file system". Nessun servizio di chown dei volumi (one-shot `volume-perms` rimosso dopo l'aggiornamento di entrambi gli ambienti prod alla 1.8.0): file di root nei volumi (`docker cp`, bind mount, restore/migrazione come root, upgrade diretto da ≤ 1.7.x) → "Permission denied", fix a mano `chown -R 33:33`; `docker-setup.sh` avvisa se una radice di volume non è scrivibile. db: `read_only` + tmpfs `/run/mysqld` e `/tmp`, `cap_add` CHOWN/SETUID/SETGID/DAC_OVERRIDE/FOWNER (entrypoint mariadb). **Immagini ≤ 1.7.x col compose nuovo**: backoffice/worker vanno, frontoffice no (copia runtime su fs read-only) → compose e immagini vanno aggiornati insieme. Processi in più nei container che richiedono altre capability → aggiungerle esplicite, verificare con `docker inspect -f '{{.HostConfig.CapAdd}}'`. `scripts/smoke-stack.sh` verifica uid 33, cap_add vuoto, read-only, sysctl 80 e zero "Read-only file system"/"Permission denied" nei log. `backoffice`/`frontoffice`/`db` dipendono da `verify-images` (`service_completed_successfully`): con `VERIFY_IMAGES` non `true` esce 0 subito. **`post-deploy-check`** (one-shot, immagine backoffice, `restart: "no"`, hardening come il worker, con `MASTER_TOKEN`): parte dopo backoffice healthy + frontoffice avviato (frontoffice senza healthcheck: lo script attende `/health/deploy` fino a `POST_DEPLOY_WAIT`=120 s), esegue `App\Services\Deploy\DeployCheck` (versioni bo = fo e = `APP_VERSION` se semver, DB, migrazioni tutte registrate, frontoffice → backoffice col token), una riga `OK`/`ERRORE` per controllo, exit 1 + evento GlitchTip (suite `post-deploy-check`) se qualcosa non va; non ferma lo stack. Endpoint: backoffice `GET /api/internal/deploy-check` (gruppo `/api/internal`, `BearerTokenMiddleware`, path esatto nei `publicPaths` di `AuthMiddleware`, solo GET quindi niente allowlist CSRF) e frontoffice `GET /health/deploy` (in testa a `index.php`, prima di config/sessione, `FrontofficeDeployStatus`: senza Bearer 401 vuoto, nessuna sonda). Guardia per immagini senza `bin/post-deploy-check.php` (≤ 1.11.x): riga ed exit 0. Ogni override immagini (smoke, e2e, compose-compat) deve fissare anche `post-deploy-check` all'immagine backoffice, altrimenti usa `:latest`; `smoke-stack.sh` richiede `post-deploy-check: OK` con `SMOKE_WORKER=new`, guardia accettata con `auto`.

### Configurazione applicativa (DB → UI)

Tutto il resto (GovPay, pagoPA, OIDC esterno, entità, App IO, mail, branding) si configura via **Backoffice → Impostazioni**, salvato in tabella `settings`. Nessuna variabile `.env` aggiuntiva.

Accesso in codice: `Config::get('ENV_KEY')` — priorità: DB (`SettingsRepository`) → `config.json` → default.

## CI/CD

**GitHub Actions** (`.github/workflows/`):

- **`ci.yml`** — PR, `merge_group` (merge queue), push su `main` (solo `trivy-fs`: `build-test` salta su push, già passato in coda; **`build-test` reale solo in coda/giornaliero/dispatch**, sulla PR il job `build-test-placeholder` con lo stesso nome fa solo `echo` — PR leggere, scelta 2026-11-21: unit, gruppo `db`, PHPStan e `composer audit` rotti si scoprono quando la coda scarta la PR, verificare in locale prima del push), giornaliero 05:00 UTC (nuovi advisory su dipendenze invariate): installa PHP 8.6, avvia solo il container `db` (backoffice/frontoffice non servono), esegue PHPUnit. DB image cachata via `docker save`/`docker load` (chiave: hash di `docker/db/Dockerfile`).
- **`docker-publish.yml`** — tag `vX.Y.Z` (sempre) o schedule giornaliero 04:30 UTC: job `setup` risolve version-resolver e, sullo schedule, esegue `scripts/ci/rebuild-check.sh` — `latest` (+`latest-YYYYMMDD`) si ricostruisce **solo con una causa reale** (commit su main dopo la label `org.opencontainers.image.revision`, `apt list --upgradable` non vuoto, latest/label/report Trivy assenti; le HIGH/CRITICAL con fix di Trivy sono **solo informative** nel riepilogo, os / lang: un rebuild senza commit corregge solo ciò che raggiunge `apt-get upgrade`, già causa b — contarle ripubblicava `latest` identico ogni giorno finché il fix non arrivava a monte; composer/base passano da autofix/dependabot = commit), causa salvata in label `gil.rebuild.reason`. Pipeline (spec D3, tag e rebuild uguali): `setup` verifica origine (tag: commit antenato di `origin/main`, altrimenti fail; ogni dispatch che builda solo da `main`) → build ×3 **push per digest, nessun tag** → Trivy bloccante → SBOM CycloneDX (Trivy) + `actions/attest` provenance + SBOM (`push-to-registry`, permesso `artifact-metadata: write` per lo storage record) + `cosign sign` keyless → job `upgrade` (test di aggiornamento dalla release precedente, vedi "Test end-to-end", bloccante con le stesse regole) e job `e2e` (parallelo a smoke, **bloccante** — nei `needs` di publish, che accetta `success` o `skipped` con `!cancelled()` ed esiti espliciti — solo se `setup.code_changed`: tag `v*`, `rebuild_latest`, rebuild per commit su main; mai sui rebuild per sole CVE/apt; `e2e/run.sh` con override dei 3 digest, report Playwright come artifact 7 giorni) → job `smoke` (`docker-compose.yml` + `docker-compose.smoke.yml` generato con i 3 `image@sha256`, `scripts/smoke-stack.sh`, progetto `gil-smoke`) → job `publish` applica i tag (liste da `metadata-action` nei build, artifact `digest-<img>` = `<img>.digest` + `<img>.tags`) a tutte e tre insieme (mai tag misto) con `imagetools create --prefer-index=false` + controllo che il tag punti al digest firmato — senza il flag un manifest singolo viene avvolto in un nuovo index (digest diverso, `cosign verify` → "no signatures found"). Verifica al deploy: `scripts/verify-images.sh <tag>` (cosign da immagine pinnata, + `gh attestation verify` se c'è `gh`). Fallimento rebuild automatico (anche smoke/publish) → issue "Rebuild automatico di latest fallito". `workflow_dispatch`: `rebuild_latest=true` forza (solo da `main`), `dry_run=true` esegue solo rebuild-check (anche da branch), senza opzioni non fa nulla. `ghcr-cleanup.yml` (settimanale, schedule cancella davvero da 2026-10-28 — `SCHEDULE_DRY_RUN: 'false'`; repo Admin su ogni package in Manage Actions access, altrimenti 403) cancella digest orfani + loro tag `sha256-<hex>*` (firme/attestazioni), mai package `*-cache`. Nuova Action non-GitHub `sigstore/cosign-installer` va nell'allowlist Actions del repo. PHP builds usano `type=gha,mode=max` + fallback `type=registry` sulle `*-buildcache:main`/`php-common-cache:main`; services usano `type=gha,mode=min` per non esaurire i 10GB di cache GHA. harden-runner `egress-policy: block` con allowlist per job: un build fallito per host "blocked" → aggiungere l'host (log post-step harden-runner). Il pre-step di harden-runner (installazione agent) gira anche con `if:` dello step falso: allowlist diversa per gamba di matrice → campo di matrice + un solo step, mai step condizionali multipli. **Job con harden-runner e tutti gli step saltati può restare appeso dopo "Cleaning up orphan processes" fino al timeout** (visto 2/2 sulla gamba db di `image-check.yml` su PR): i job segnaposto non usano harden-runner.

Tag immagini (verificati su GHCR): tag git `vX.Y.Z` → `:X.Y.Z` (senza `v`, es. `1.6.8`), `:X.Y`, `:latest`; rebuild automatici → `:latest` + `:latest-YYYYMMDD`. Pre-release `vX.Y.Z-<pre>` (es. `v1.7.0-rc1`): pipeline completa ma solo `:X.Y.Z-rc1` (mai `latest`/`X.Y`/`latest-*`, ricontrollato nel job `publish`), nessuna GitHub Release. Ordine publish: tag versione delle 3 immagini → `latest-*` → `latest`, 3 tentativi per `imagetools create`. Tag `vX.Y.Z` non pre-release: job `release` crea la GitHub Release se assente (`--generate-notes`) e allega per immagine `*.cdx.json` (SBOM) + `*.intoto.jsonl` (bundle Sigstore provenance, `gh attestation verify --bundle`). `APP_VERSION` nel compose seleziona la versione di tutte e 3 le immagini (rollback = `APP_VERSION` precedente; `db` downgrade solo con restore backup — migrazioni irreversibili). `db` ha healthcheck `healthcheck.sh --connect` e backoffice/frontoffice `depends_on: db: service_healthy`. **Non aggiungere `--innodb_initialized`**: richiede `.my-healthcheck.cnf` con credenziali valide — volumi vecchi o ripristinati da dump restano unhealthy per sempre e lo stack non parte; `--connect` passa anche su access denied e fallisce durante l'init (skip-networking).

**Note di rilascio**: unica fonte = GitHub Release (`--generate-notes` nel job `release`), categorie in `.github/release.yml` per etichetta (`security`, `enhancement`, `bug`, `dependencies`, resto in Altro). Etichette dal titolo della PR (`pr-labels.yml`, `pull_request_target` senza checkout, titolo solo via env): `feat` → enhancement, `fix` → bug, `sec`/`fix(security)`/"security" nel titolo → anche security; solo aggiunta. Il titolo della PR (= subject dello squash) decide quindi la categoria: va scritto Conventional Commits. Nessun `CHANGELOG.md` (rimosso, era fermo alla 1.0.0beta).

**Release `vX.Y.Z`**: `publiccode.yml` (`softwareVersion`, `releaseDate`, eventuali `features`) va aggiornato **nella stessa PR** che prepara la release (mai PR separata dopo il tag); il tag si crea dopo il merge, sul commit di main che contiene il bump (`git tag -a vX.Y.Z origin/main -m vX.Y.Z && git push origin vX.Y.Z` — solo quel tag, mai `--tags`; "Bypassed rule violations" nel push è atteso: creazione tag `v*` riservata agli admin). Smoke del publish fallito con `error creating lease: Canceled ... context canceled` durante il pull = errore transitorio Docker: `gh run rerun <id> --failed` riparte dallo smoke senza rebuild, nessun tag spostato.

**Sicurezza CI** — `ci.yml`: `composer audit` (blocca su deps vulnerabili note) + job `trivy-fs` (vuln/secret/misconfig, bloccante HIGH/CRITICAL; entrambi required check). **Gate differenziali** (come ComunicaPA): su PR e `merge_group` `composer audit` (tutte le severità + abbandonati), Trivy fs vuln e Trivy immagine (`image-check.yml` in coda, rispetto alla `latest` pubblicata) bloccano solo i finding **nuovi** rispetto alla base (`scripts/security/diff-gate.mjs` + `findings.mjs`, preso da `.base/` quando esiste: una PR non può indebolire il gate che la giudica; exit 2 su JSON non valido, mai verde su report rotto). Assoluti: push/schedule/dispatch, secret+misconfig sempre, Trivy sui tag `v*`; il rebuild di `latest` in `docker-publish.yml` blocca solo regressioni rispetto alla `latest` attuale. Checkout base in `.base/`: in `build-test` sparse (composer.json/lock + scripts/security) e rimosso dopo l'audit; in `image-check` solo DOPO il build (fuori dal contesto Docker); in `trivy-fs` escluso con `skip-dirs`. `composer audit --locked -d .base` non richiede `vendor/`. `docker-publish.yml`: Trivy scan per immagine buildata (backoffice/frontoffice/db), bloccante su CRITICAL/HIGH fixabili. `semgrep.yml`: SAST PHP (bloccante diff-aware su PR e `merge_group`, report-only su push/schedule). `scorecard.yml`: OpenSSF Scorecard (postura repo, alert esclusi da `security-alerts.yml`). `security-alerts.yml`: job giornaliero che apre/aggiorna una issue con gli alert code scanning e Dependabot high/critical aperti su main; richiede il permesso "Dependabot alerts: Read" per la GitHub App GIL bot (senza, warning + fallimento a fine job). **CodeQL default setup attivo** (suite extended, solo `actions` + `javascript-typescript`) — **CodeQL default setup NON gira in `merge_group`** (verificato 2026-11-02: zero analisi CodeQL su ref `gh-readonly-queue/*` per PR #128–#134, presenti solo semgrep/Trivy; CodeQL solo PR, push main, schedule) — **non aggiungere la regola `code_scanning` CodeQL al ruleset**: in coda resterebbe in attesa di risultati che non arrivano. Al suo posto il job `codeql-gate` di `ci.yml` (solo `pull_request`, saltato in coda = verde): `scripts/ci/codeql-gate.sh` aspetta il check `CodeQL` (app `github-advanced-security`) sul commit della PR e ne riporta l'esito; CodeQL mai partito dopo 10 min → avviso e passa. Rivalutare solo se GitHub abilita il default setup su merge group. **CodeQL non supporta PHP** (coperto da semgrep), non riprovare `codeql-action` con `languages: php` (rifiutato a `init`, lingue supportate: c-cpp/csharp/go/java-kotlin/js-ts/python/ruby/swift). `.trivyignore.yaml` a root per eccezioni Trivy: ognuna con `paths` (limitata al file/binario dove vale, mai globale), `statement` con motivo e condizione di rimozione, opz. `expired_at` (rivalutare quando dependabot ecosistema `docker` apre bump). Formato YAML verificato su Trivy 0.76: path sbagliato → eccezione non applicata. Secret scanning + push protection e private vulnerability reporting attivi (repo settings).
- **`security-autofix.yml`** (giornaliero 02:30 UTC, CI fallita su main, dispatch `force`/`dry_run`; logica `scripts/security/autofix.mjs`, config `autofix.config.json`): una PR per correzione (branch `security-autofix/*`, commit verificato via `gh-commit.mjs` solo su `composer.lock`/`Dockerfile`/`docker/db/Dockerfile`, auto-merge in coda). Composer: versione corretta più **bassa**, ≥48 h (Packagist p2 `time`), stesso repository sorgente della versione installata (Packagist non ha firme: è l'unico controllo di provenienza, `force` salta solo l'età); `composer update <pkg> --with <pkg>:<ver> --no-install --no-scripts --no-plugins` nel container `composer:` fissato nel Dockerfile, repo montato `:ro` tranne `composer.lock` (composer.json intoccabile: vincolo che esclude la correzione = non correggibile), poi `composer audit` di verifica. Immagini base: digest più recente dello stesso tag (registry = fonte del digest, Docker Hub API solo per la data, devono coincidere), adottato solo se toglie CVE presenti nella base fissata (scansione vecchio vs nuovo digest: le CVE dei nostri layer non contano). npm e abbandonati solo segnalati. PR con check falliti → chiuse e correzione esclusa (marcatore `<!-- autofix-excluded pkg@ver -->` nell'issue "Autofix sicurezza: correzione fallita": toglierlo per riprovare). Bind mount Docker Desktop Windows = root 0644: in locale `apply` gira senza `-u`.
- **Gotcha `trivy-action`**: tag richiedono prefisso `v` (`v0.36.0`, non `0.36.0`). `.trivyignore.yaml` a root NON auto-rilevato — va passato esplicito `trivyignores: ${{ github.workspace }}/.trivyignore.yaml` (l'action accetta un solo file YAML, non una lista). **Bug non ovvio**: con `format: sarif` disattiva silenziosamente `--severity` (scan tutte le severità) a meno di `limit-severities-for-sarif: true` — senza, il gate `exit-code` scatta anche su CVE fuori soglia configurata. Immagini vanno scansionate by build digest (`steps.build.outputs.digest`), mai by tag — i tag semver di `metadata-action` non sempre coincidono col `version` di `version-resolver`.
- **Debug job CI fallito**: `gh api repos/<org>/<repo>/actions/jobs/<job_id>/logs` per il log completo — più affidabile di `gh run view --log` su run ancora in corso.
- **Merge queue** (dopo l'attivazione nel ruleset): le PR passano dalla coda, che testa ogni PR sul tip aggiornato di main — niente più `update-branch` manuale né job `update-behind` in `dependabot-automerge.yml` (`gh pr merge --auto --squash` = accoda). Required check, nomi esatti: `build-test`, `integration-tests`, `trivy-fs`, `semgrep`, `dependency-review`, `trivy-image (backoffice|frontoffice|db)`. `image-check.yml` costruisce e scansiona Trivy le 3 immagini solo in `merge_group`/`workflow_dispatch` (sulla PR gira un job `placeholder` matrice con lo stesso nome, solo `echo`, senza harden-runner: un job matrice saltato per `if:` a livello di job non crea check e bloccherebbe la coda). semgrep in coda è diff-aware su `merge_group.base_sha`. Stesso schema segnaposto per `build-test` e `integration-tests` in `ci.yml` (job `*-placeholder` con `name:` uguale, solo PR). Passi comuni dei due job reali in composite action locali `.github/actions/php-deps` (setup-php con `tools: composer:X.Y.Z`, letto dal controllo di allineamento col Dockerfile) e `.github/actions/test-db` (db del compose su 3307); Dependabot le vede via `directories: /.github/actions/*`.
- **Dopo uno squash merge**, i branch costruiti sopra il branch mergiato si ribasano con `git rebase --onto origin/main <vecchio-tip>` (un rebase normale ripropone i commit già squashati). L'auto-merge si perde su conflitto o quando la coda scarta la PR: rilanciare `gh pr merge N --auto`. `gh run rerun` di una run `merge_group` scartata è inutile (il commit di coda non esiste più).
- **(Legacy, senza merge queue) `gh pr merge` con branch "behind" la base**: fallisce con "head branch is not up to date". Fix: `gh api -X PUT repos/<org>/<repo>/pulls/<N>/update-branch`, poi poll `gh pr view <N> --json mergeStateStatus` finché non torna `CLEAN` (passa per `BLOCKED` mentre CI rigira sul nuovo commit) prima di ritentare il merge.
- **Test locale immagini GHCR** (Windows git-bash): `MSYS_NO_PATHCONV=1 docker run --rm -v //var/run/docker.sock:/var/run/docker.sock -v "$(pwd)://workdir" -w //workdir aquasec/trivy:<versione pinnata nell'input version: dei trivy-action> image ...` — senza `MSYS_NO_PATHCONV=1` e doppio slash iniziale, git-bash rovina i path `-v`.
- **`main` protetto** (ruleset "Main Branch" id `8751474`, `enforcement:active`, dalla Fase 1 della baseline sicurezza `docs/superpowers/specs/2026-10-27-ci-cd-security-baseline-design.md`): PR obbligatoria (0 approvazioni — team piccolo, scelta deliberata — thread risolti, solo squash), required check `build-test`+`trivy-fs` vincolati a GitHub Actions (`integration_id` 15368), no force-push/delete, nessun bypass. Tag `v*` protetti (ruleset `release-tags`, solo admin). Repo: solo squash merge, branch cancellati al merge. Emergenze: `docs/security/break-glass.md`.
- **Binario Trivy pinnato via input `version:`** in tutti gli step `trivy-action` (default dell'action resta indietro, dependabot non lo aggiorna). `toolchain-version-check.yml` (settimanale, matrix trivy+semgrep+cosign+playwright — playwright: `@playwright/test` in `e2e/package.json`+lock e immagine runner in `e2e/docker-compose.e2e.yml`, aggiornati insieme) apre una **PR** di aggiornamento (branch `toolchain/<tool>-<versione>`, commit verificato via GraphQL `scripts/security/gh-commit.mjs` col token GitHub App GIL bot — servono Contents/Pull requests/**Workflows** write — solo sui file del tool, mai auto-merge) quando esce una release più nuova da ≥7 giorni; chiude la vecchia issue "Aggiornare <tool> a …". Il job fallisce se i punti divergono. Stesso job per l'immagine `semgrep/semgrep` (versione+digest in `semgrep.yml`) e per l'immagine cosign: servizio `verify-images` del compose (tag `vX.Y.Z-dev` = variante distroless debug della stessa release, non versione di sviluppo; serve `/busybox/sh`) + `COSIGN=` in `scripts/verify-images.sh` (tag `vX.Y.Z`), stessa versione, digest diversi (uno per variante, entrambi pubblicati da sigstore a ogni release). Niente gate bloccante su CI di proposito: fermerebbe ogni PR il giorno di una release.
- **Copertura PHPUnit**: `--coverage-text` nel log su PR; in `merge_group` anche HTML + Clover come artifact `coverage-<run_id>` (7 giorni), informativa senza soglie.
- **Test degli script di sicurezza/CI** (`node --test scripts/security/test/*.test.mjs`, step in `build-test`): sempre su copie fisse in `scripts/security/test/fixtures/`, mai sui file vivi del repo. Gli script shell (`scripts/ci/rebuild-check.sh`, `scripts/verify-images.sh`) sono testati lanciandoli veri con `docker`/`gh`/`curl` finti in testa al PATH (`test/stub.mjs`, `systemBin()` per un PATH senza comandi reali: sui runner `gh` sta in `/usr/bin`) e repo git temporaneo; servono `bash`, `git`, `jq` (presenti sui runner; in locale su Windows senza jq: `docker run node:22-bookworm` + `apt-get install jq`). Un check sul comando passato a un container (es. `apt-get update --error-on=any … || exit 3`) va asserito sugli argomenti registrati dallo stub, che non lo esegue.
- **Tutte le Action in tutti i workflow pinnate per commit SHA** (`# vX` a commento) — dependabot ecosistema `github-actions` apre PR per bump.
- **Copertura righe modificate** (`build-test`, solo `merge_group`, bloccante): `diff-cover` (versione esatta con hash in `scripts/ci/requirements-diffcover.txt`, venv sul runner) sul `coverage/clover.xml` contro `merge_group.base_sha`, soglia **70%**, report nel summary. Misura solo ciò che il clover misura: `app/` (`<source>` di `phpunit.xml`) senza il gruppo `integration` — file assenti dal report (es. `backoffice/src`) sono ignorati, non scoperti; nessuna riga misurata nel diff → passa. Aggiungere `backoffice/src` a `<source>` farebbe contare come scoperti i controller esercitati solo dai test di integrazione (quasi ogni PR sui controller fallirebbe): prima unire la copertura del job `integration-tests`.
- **PHPStan livello 5** in CI (`phpstan.neon`, `treatPhpDocTypesAsCertain: false`: i PHPDoc dei client generati dichiarano non-null campi che GovPay/pagoPA omettono, quindi i controlli difensivi su tipi solo-PHPDoc NON vanno tolti per far contento PHPStan; no baseline — ogni errore va risolto o annotato `@phpstan-ignore-next-line` con motivazione puntuale sulla riga immediatamente precedente, mai in un blocco commento multi-riga: la riga "next" è quella subito dopo l'ultima riga di commento, non dopo l'inizio del blocco).
- **`nosemgrep: <rule-id>` stesso vincolo**: il commento deve stare sulla riga ESATTA prima del match riportato da semgrep (non della statement/blocco che lo contiene) — un commento anche solo 2-3 righe più in alto non sopprime nulla, verificare sempre con un re-scan.
- **semgrep motore "generic"** (regole `generic.html-templates.security.*`) non capisce sintassi Twig — falsi positivi su testo dentro `<span>`/`<div>` scambiato per attributi. Verificare sempre con `grep -rE '(href|src|class|value)=\{\{'` sui template prima di fidarsi di un finding di questa categoria: se zero match reali, è rumore del motore, escludere con `--exclude-rule` (mai baseline cieca).
- **`.semgrepignore`** esclude `govpay-clients/`/`pagopa-clients/` (spec OpenAPI vendorizzate — `use-of-basic-authentication` descrive il security scheme REALE dell'API upstream, non nostro).
- **Trivy `DS-0002`** ("Image user should not be root") in `.trivyignore.yaml` con `paths: docker/db/Dockerfile`, solo lì (mariadb: entrypoint ufficiale root → chown datadir → gosu `mysql`; uno USER esplicito lo romperebbe). Il `Dockerfile` PHP ha `USER www-data` e non ne ha bisogno: un altro Dockerfile senza USER viene segnalato.
- **Dependabot `cooldown.default-days` minimo accettato dalla regola semgrep `dependabot-missing-cooldown` è 7** — un valore più basso (es. 3) continua a essere segnalato come mancante.
- **Tutti i workflow hanno `concurrency` + `timeout-minutes`**: `cancel-in-progress:true` ovunque tranne `docker-publish.yml` (`false` — un push ghcr interrotto a metà può corrompere un digest).

## Convenzioni di sviluppo

- **CSRF globale backoffice**: `CsrfMiddleware` (backoffice/src/Middleware) (dopo Session/Flash, prima di Setup/Auth) richiede su ogni POST/PUT/PATCH/DELETE il token di sessione `cron_csrf` (`JobControlCsrf`) in campo `csrf_token` (anche multipart) o header `X-CSRF-Token`; accetta nel campo anche i token per-controller (impostazioni/backup/mapping/rendicontazione). Fallimento: JSON/XHR -> 403 `{success,ok,message,error}`, form -> flash + 303 al Referer same-origin (o `/`). Il token e' in `<meta name="csrf-token">` di `base.html.twig`; `assets/js/csrf-guard.js` aggiunge hidden `csrf_token` ai form POST (incluso `form.submit()`) e `X-CSRF-Token` a fetch/XHR same-origin: nuovi template che estendono `base` non fanno nulla. Template standalone (non `base`) devono includere meta+script. Allowlist `CsrfMiddleware::EXCLUDED_PATHS`: `/api/frontoffice/*` (Bearer MASTER_TOKEN) e `/setup*` (token wizard proprio). **Nuove route `/api` con Bearer vanno aggiunte all'allowlist**, altrimenti 403/303.
- **Header di sicurezza / CSP** (backoffice e frontoffice, `runtime-base`): `apache/security-headers.conf` (CSP, `ServerTokens Prod`/`ServerSignature Off`, nosniff, X-Frame-Options, Referrer-Policy, `Permissions-Policy`, `Cross-Origin-Opener-Policy: same-origin`, HSTS 1 anno solo su HTTPS diretto o con `X-Forwarded-Proto: https` — senza `includeSubDomains`; `X-XSS-Protection` tolto; **unico punto degli header**: un `Header set` in `public.htaccess` viene applicato dopo e li sovrascrive; test `e2e/tests/00-header-sicurezza.spec.ts`) + `docker/php/gil-security.ini` (`expose_php=Off`, cookie di sessione HttpOnly/SameSite=Lax/strict mode; `docker/php/` in deroga a `.dockerignore`). CSP: tutto `'self'`, `'unsafe-inline'` SOLO per script e stili (template con `<script>` inline, `on*=` e `style=` — toglierlo richiede prima di spostarli in file o nonce), niente `form-action` (il checkout pagoPA arriva via redirect dopo un POST interno e Chrome applica `form-action` anche ai redirect). **Una nuova risorsa esterna (CDN, iframe, fetch verso altri host) va prima aggiunta alla CSP**, altrimenti viene bloccata: la fixture e2e (`e2e/tests/support/test.ts`, `cspGuard`) fa fallire il test con una violazione CSP in console. `ServerTokens`/`ServerSignature` di Debian (`conf-available/security.conf`) commentati nel Dockerfile: caricati dopo in ordine alfabetico, sovrascriverebbero i nostri.
- **Cookie di sessione backoffice**: parametri impostati da `SessionMiddleware::configureCookieParams($_SERVER)` nel bootstrap (`backoffice/src/bootstrap/app.php`), PRIMA dei middleware: `CurrentPathMiddleware` gira prima di `SessionMiddleware` (LIFO) e apriva la sessione con i default PHP (`PHPSESSID` senza HttpOnly/SameSite, trovato da ZAP). Test `tests/Middleware/SessionCookieParamsTest.php`. I form pubblici (login, password dimenticata, reset) hanno `csrf_token` nel markup (`job_csrf_token()`), non solo iniettato da `csrf-guard.js`: login funzionante senza JS (`e2e/tests/06-login-senza-js.spec.ts`).
- **CSP frontoffice senza `'unsafe-inline'` negli script** (`apache/frontoffice-csp.conf`, solo immagine frontoffice; il backoffice resta su `security-headers.conf`): nei template frontoffice niente `<script>` inline, handler `on*=` o `href="javascript:"` (bloccati dal browser, la pagina si rompe in silenzio). JS in `frontoffice/public/assets/js/fo/*.js` (statici, nessun `{{ }}`), caricati con `<script src="{{ asset('/assets/js/fo/...') }}">` dove stava l'inline. Token, traduzioni e dati di pagina: `partials/fo-data.html.twig` (blocco `application/json`, `JSON_HEX_*`) letto da `fo/i18n.js` → `GovPayUi.csrf`, `GovPayUi.data`, `GovPayUi.t('testo')` (textContent/title/alert), `GovPayUi.th('testo')` (escape HTML, per `innerHTML`); nuova stringa → aggiungerla in `fo-data`. Vincoli in `tests/Architecture/FrontofficeCspTest.php`; in e2e la fixture `cspGuard` fa fallire ogni test con violazioni CSP in console.
- **Branch**: solo `main` (feature branch → PR squash → main). `dev` dismesso (fermo da maggio 2026)
- **PHP**: PSR-4 autoloading via Composer; namespace `App\` per librerie condivise
- **Routing**: Slim 4 con middleware per autenticazione e CSRF
- **Template**: Twig 3 con estensioni custom; i18n via file JSON in `locales/`
- **Twig 3**: `{% for item in list if condition %}` rimosso — usare `list|filter(p => condition)` al posto
- **SSL**: `SSL=on` attiva HTTPS diretto su Apache; `SSL=off` per deploy dietro reverse proxy (es. Portainer + Traefik). Usa `SSL_HEADER` per X-Forwarded-Proto in modalità proxy.
- **Traefik (opzionale)**: `docker-compose.traefik.yml` (Portainer *Additional paths*) espone backoffice/frontoffice via label del provider docker sulla rete esterna `TRAEFIK_NETWORK` e chiude le porte host (`ports: !reset []`). Hostname e middleware solo da variabili (`TRAEFIK_HOST_*`, `TRAEFIK_BACKOFFICE_MIDDLEWARES`), nessun valore di un ente nel repo. Con l'override `TRUSTED_PROXIES` = subnet di quella rete: le richieste arrivano dall'IP del container Traefik, non dal gateway della porta pubblicata. `TRUSTED_PROXIES` accetta IP esatti, CIDR IPv4/IPv6 e `*`: unica regola in `App\Security\TrustedProxies`, usata da `RateLimiter::getClientIp` (backoffice) e `frontoffice_client_ip` — non reintrodurre confronti `in_array` sulla stringa.
- **Autenticazione operatori**: sessione PHP + token GovPay; `sslheader` come metodo auth alternativo
- **Debug**: variabile `APP_DEBUG` nel `.env`; toggle disponibile nell'UI backoffice
- **cURL PHP 8.5+**: `curl_close()` deprecated — scrive notice su stdout e rompe `header()`. Usare `unset($ch)` invece.
- **`E_STRICT` PHP 8.4+**: costante deprecata/senza effetto — referenziarla in bitmask (`error_types`, `error_reporting()`) genera essa stessa un `E_DEPRECATED`. Non usarla più in nuove maschere di errore.
- **GovPay `tipo_bollo`**: API pagamenti ritorna `'Imposta di bollo'` (stringa), non `'01'` — client generato fallisce deserializzazione e fa raw fallback. Atteso, non bug GIL. `normalizeTipoBolloForBackoffice()` in `PendenzeController` converte; frontoffice usa sempre `'01'` hardcoded.
- **MBT allegato XML**: pendenza pagata con `voci[].riscossioni[tipo='MBT']` contiene `allegato.testo` (base64 XML marca da bollo) — già nei dati della pagina, servire client-side via Blob API senza extra chiamata GovPay.
- **`ObjectSerializer::sanitizeForSerialization`**: ritorna `stdClass`, non `array`. Prima di accedere a chiavi usare `$arr = is_array($raw) ? $raw : (json_decode(json_encode($raw, JSON_UNESCAPED_SLASHES), true) ?: [])`.
- **`app_debug` Twig global**: nei template backoffice usare `{% if app_debug %}`, NON `{% if app.debug == 'true' %}`. Il global è registrato in `web.php` come `$twig->addGlobal('app_debug', $displayErrorDetails)`.
- **Pattern tab Impostazioni GovPay-side**: dati che vivono in GovPay (non in `settings` DB) vengono fetchati in `ImpostazioniController::index()` quando `$tab === 'X'` e passati a Twig. Bottoni di aggiornamento sono AJAX su endpoint dedicati. Non usare `SettingsRepository` per dati GovPay.
- **Pattern sidecar frontoffice**: il frontoffice NON chiama GovPay/pagoPA direttamente. Ogni operazione GovPay/pagoPA/DB-business va in `FrontofficeApiController` (backoffice) e chiamata con `frontoffice_backoffice_api()`. Le API sidecar seguono il pattern `jsonOk/jsonError` esistente (HTTP 200 + `success` bool). Eccezione: streaming PDF usa risposta binaria diretta. Non aggiungere credenziali GovPay alle env del container frontoffice.
- **Autenticazione frontoffice cittadini**: OIDC esterno via Authorization Code + PKCE. Configurabile da Backoffice → Impostazioni → Frontoffice. Tipo `none` = accesso libero senza login.
- **`return_to` / redirect post-login e logout frontoffice**: sempre `App\Security\SafeReturnPath::normalize()` (solo percorso locale, `//host` e `/\host` → `/`). Il vecchio controllo "inizia con `/`" lasciava passare `//attacker.example` (open redirect).
- **`session_regenerate_id(true)` post-login**: chiamato dopo aver scritto `$_SESSION['frontoffice_user']` nel path OIDC callback. Non rimuovere — previene session fixation.
- **Single-session backoffice**: `AuthMiddleware` verifica `$_SESSION['session_token']` contro `users.session_token` in DB (`UserRepository::getSessionToken`/`updateSessionToken`) — login più recente invalida sessioni precedenti dello stesso utente. Una sessione PHP fabbricata a mano (es. per test/debug) deve settare entrambi i valori allineati, non solo `$_SESSION['user']`, altrimenti `AuthMiddleware` la considera "soppiantata" e redirige a `/login`.
- **Errore cron `"Unmatched '}'"` / `"Unmatched '{'"`**: non è regex/PCRE — è `ParseError` PHP nativo per graffa extra/mancante in un file, catturato genericamente da `catch(\Throwable)` di `JobRunner` (worker) e loggato come errore del giro. Lint mirato per isolare il file rotto: `docker exec gil-backoffice sh -c "find /var/www/html/app /var/www/html/scripts /var/www/html/backoffice/src -name '*.php' | while read f; do php -l \"\$f\" >/tmp/l 2>&1 || cat /tmp/l; done"`.
- **`docker-compose.override.yml` non monta `app/` live** (solo `./debug`) — `docker exec ... php -l file` dentro il container linta l'immagine buildata, non i sorgenti locali appena editati. Per verificare un fix nel container serve `docker compose up -d --build`; in alternativa lintare il file locale con `php -l` sull'host.
- **GovPay pendenza `stato=ESEGUITO`**: qualsiasi PUT di aggiornamento viene rifiutato con `VER_003` ("stato che non consente l'aggiornamento"), indipendentemente dai campi inviati. `PendenzeController::addNotificationToPendenza()` (allegare notifiche a `datiAllegati.notifiche`) funziona solo su pendenze non ancora pagate — non utilizzabile per annotare pendenze già riscosse.
- **Rendicontazione GovPay `iuv` vs `numeroAvviso`**: bridge legacy (Geri/Dilazione) indicizza sul numero avviso completo (aux digit + IUV, 18 cifre, es. `300607000007021733`), non sullo IUV corto GovPay (17 cifre, es. `00607000007021733`). `RendicontazioneEngineService` paddda prima di `LegacyRendicontazioneBridgeClient::invia()` — non rimuovere il padding, causa "Rata non trovata" silenzioso lato bridge (mai su Sentry, `esito=false` inghiottito in `markErrore`). Lookup GovPay diretto by avviso: `GET /pendenze/byAvviso/{idDominio}/{numeroAvviso}` (`PendenzeController::fetchPendenzaByAvvisoRaw`).
- **Gap routing rendicontazione senza `ERRORE`**: se `RendicontazioneRouter::decide()` non matcha GERI/DILAZIONE per una pendenza che dovrebbe, il motore la marca `GESTITO` nel ramo auto (`RendicontazioneEngineService::processaRigaSpecifica`) SENZA mai chiamare il bridge — nessuna riga `ERRORE`, nessuna traccia. Se un pagamento risulta incassato su GovPay ma non registrato lato gestionale esterno, verificare qui prima di fidarsi dello stato `GESTITO` in `flussi_rendicontazioni`.
- **`scripts/legacy-bridge/rendicontazione_bridge.php` nel repo è solo riferimento**: il file realmente deployato (`servizi.comune.montesilvano.pe.it`, path tipico `/pagopa/gestionale/rendicontazione_bridge.php`) può divergere — copiato a mano, nessuna pipeline di sync. Caso reale: `Authorization` header non arrivava a `$_SERVER['HTTP_AUTHORIZATION']` per config Apache/PHP-CGI del server legacy (401 anche con token corretto), servito fallback `getallheaders()`. Se tocchi questo file, applica il fix su entrambe le copie o il repo diventa fuorviante.
- **pagoPA CheckoutEc `postCarts` 422 "Invalid payment notice data"**: `PaymentNotice` valida lato client PRIMA della rete (notice_number esatt. 18 char, fiscal_code 11, company_name/description ≤140 → `InvalidArgumentException` se sballato) — un 4xx/5xx di rete quindi vuol dire payload già schema-valido, rifiuto semantico pagoPA/nodo (avviso già pagato/annullato, o lock temporaneo per pagamento con stessa notice in corso). GovPay `StatoPendenza` non ha stato "in corso" (solo ESEGUITA/NON_ESEGUITA/ESEGUITA_PARZIALE/ANNULLATA/SCADUTA/INCASSATA/ANOMALA) — il lock è invisibile a GIL, non distinguibile da "già pagato" nel body ProblemJson. `FrontofficeApiController::checkoutCarrello()` intercetta questo caso → 409 dedicato invece di 503 generico.
- **`Logger::error()/warning()` sono metodi d'istanza**, non statici — `Logger::error(...)` compila ma fatal-erra a runtime ("Non-static method... cannot be called statically"). Sempre `Logger::getInstance()->error(...)`. Grep di controllo: `grep -rn "Logger::(error|warning|info|debug)(" app/ backoffice/src/`.
- **Namespace sbagliato `App\Services\Logger` (la classe vera è `App\Logger`)** trovato in un `catch` — compila (nessun `use`, FQCN risolto a runtime), fatal-erra solo quando quel branch di errore esegue davvero, quindi invisibile finché non serve loggare l'errore che dovrebbe catturare. Stesso grep di sopra non lo becca (`Logger::getInstance` è corretto sintatticamente) — cercare `\\App\\Services\\Logger` esplicitamente.

## Integrazioni esterne

| Servizio | Uso |
|---|---|
| GovPay | Core pagamenti, rendicontazione, ricevute |
| pagoPA Checkout | Gateway pagamento online |
| pagoPA Biz Events | Recupero ricevute |
| @e.bollo (pagoPA) | Acquisto e validazione Marca da Bollo Telematica |
| pagoPA GPD | Gestione posizioni debitorie |
| App IO | Notifiche e pagamenti cittadini |
| OIDC Esterno | Autenticazione opzionale cittadini (Authorization Code + PKCE) |

## Nuove Funzionalità Chiave (Maggio–Agosto 2026)

> Sezione cronologica non archiviata — rivedere/potare le voci più vecchie
> quando confluiscono stabilmente nelle sezioni architetturali sopra.

1. **Riprogettazione UI Backoffice**:
   - **Dashboard in tempo reale**: Grafici combinati Chart.js (trend mensili incassi e transazioni), doughnut split flussi interni (GovPay) vs esterni (Biz Events), e breakdown per tipologia di pendenza (Top 6 predefinita ed espansione a tutte con bottone toggle e animazione client-side).
   - **GIL Services Hub**: Gestione asincrona AJAX dei demoni contabili (`biz`, `tefa`, `ragioneria`, `pendenze-massive`) direttamente dalla home per i superadmin (pausa, esegui ora, log di esecuzione).
   - **Gerarchia Visiva**: Sidebar con icone FontAwesome nidificate, testate delle card compatte ed allineate a sinistra con paginazione integrata, e badges di stato a contrasto elevato in tinte pastello con bordi coordinati.
   - **Piani di Rateizzazione Lineari**: Algoritmo automatico in JS che ricalcola scadenze, frequenze di intervallo e importi residui in tempo reale al cambio di qualsiasi campo (redistribuzione progressiva), eliminando tutti i vecchi bottoni "Ricalcola".
   - **Datepicker Contabile**: Premium Date Picker (Litepicker) con input manuale sbloccato (validazione anni bisestili) e pulsanti rapidi preimpostati per ragioneria (*Mese Corrente*, *Mese Precedente*, *Anno Corrente*, *Anno Precedente*, *Azzera*) uniformati su tutte le 6 ricerche/report contabili e disposti in una griglia orizzontale affiancata senza wrapping orizzontale.

2. **Ottimizzazione Mobile & UI Frontoffice**:
   - Hamburger menu a scomparsa per i link principali e selettore lingua compresso in `<select>` nativo su mobile.
   - Rimozione di qualsiasi overflow orizzontale (gap bianchi fissati con `overflow-x: hidden`).
   - Pulsanti primari isolati graficamente da override dei colori di link, garantendo testo bianco ad alto contrasto (#ffffff) in tutti gli stati (`:hover`, `:focus`, `:active`).
   - Allineamento ed uniformazione della pagina "Paga un avviso" (`avviso.html.twig`) al design system, eliminando clipping di layout.
   - Percorsi di checkout errore/annullamento arricchiti con pulsante "Vai al carrello" e restrizione dell'area personale solo ad utenti loggati.

3. **Marca da Bollo Telematica (@e.bollo)**:
   - Integrazione completa del flusso di inserimento e pagamento del bollo telematico, sia in backoffice che in frontoffice (`bollo.html.twig`). Legacy: nessun avviso stampabile né email/App IO alla creazione (avviso MBT non pagabile presso PSP), template `avviso-bollo` e route `/avviso-bollo` rimossi. Per gli sportelli: backoffice `GET /pendenze/{id}/promemoria-bollo` (bottone "Promemoria con QR" nel dettaglio, solo `NON_ESEGUITA`) stampa un QR col link firmato `/link/checkout` (30 giorni) che avvia il pagamento dal portale; mai il codice `PAGOPA|002|…` né il numero avviso in chiaro.
   - **Modalità `legacy`** (pendenza GovPay con voce MBT, fino a 5 documenti): checkout GovPay (`GOVPAY_CHECKOUT_URL`) → pagoPA standard (`frontoffice_resolve_bollo_checkout_url()`). Con GovPay 3.7.9 + stazione su primitive v1 ogni pagamento avviato presso PSP (Checkout, app, PSP fisici) fallisce: GovPay risponde a `paGetPayment` v1 con `PAA_SEMANTICA` "Il versamento contiene una marca da bollo telematica, non ammessa per pagamenti ad iniziativa psp". Non correggibile da GIL.
   - **Modalità `v2`** (`pagopa.ebollo_mode=v2`, spec `pagopa/pagopa-api` `openapi/e_bollo_20_v2.json`): nessuna pendenza GovPay, la posizione la crea `pagopa-mbd-service/v2` (`createMbdV2`, una marca per richiesta). Codice: `App\Services\Ebollo\*` (payload, client con host pagoPA in allowlist, `EbolloService`), tabella `ebollo_richieste` (migrazione 039, token link solo come sha256), lavoro worker `ebollo`, frontoffice `/pagamento-bollo` (ramo v2, PRG 303 al checkout) + `/bollo/esito?t=` + `/bollo/ricevuta`, sezione in `/pendenze`, backoffice `/pagamenti/marche-bollo`. Ricevuta (`getPaymentReceiptsV2`, base64) servita sempre come allegato con CSP sandbox. Limiti anti-abuso: 3/10 min per IP (fail-closed), 5/giorno per CF, tetto giornaliero `pagopa.ebollo_max_giornaliere`. L'API non ha scadenza né annullamento: `ebollo_giorni_validita` è solo locale (SCADUTA, il NAV resta pagabile). Date/età sempre calcolate in SQL (fusi PHP/MariaDB possono differire). `testEBollo` = GET ricevuta su NAV fittizio (404 = chiave ok), mai creare posizioni.

4. **Tab Conti di Accredito (IBAN) in Impostazioni (Giugno 2026)**:
   - Nuovo tab `iban` in `Impostazioni → GovPay → Conti di accredito` per visualizzare, aggiungere, modificare e abilitare/disabilitare IBAN direttamente da GIL.
   - Dati **solo in GovPay**, niente `SettingsRepository`. Client: `GovPay\Backoffice\Api\EntiCreditoriApi` (già in `govpay-clients/`).
   - Pattern server-side: `ImpostazioniController::index()` fetcha GovPay quando `$tab === 'iban'` e passa `iban_list`, `iban_json`, `iban_error` a Twig. Bottone "Aggiorna" è AJAX (`GET /impostazioni/iban/list`).
   - Route: `GET /impostazioni/iban/list`, `POST /impostazioni/iban/save`, `POST /impostazioni/iban/toggle`. Metodi: `ibanList()`, `ibanSave()`, `ibanToggle()` in `ImpostazioniController`.
   - Template: `backoffice/templates/impostazioni/tab-iban.html.twig`. Nav link sotto "Dati dominio" nella sezione GovPay.
   - Disabilita con `abilitato=false` — non esiste endpoint DELETE nell'API GovPay.
   - **Gotcha `ObjectSerializer::sanitizeForSerialization`**: ritorna `stdClass`, non array. Usare `json_decode(json_encode($raw), true)` prima di leggere le chiavi (come in `ConfigurazioneController`).
   - **Gotcha `app_debug` Twig**: nei template è globale `app_debug` (booleano/stringa da `web.php:1129`), NON `app.debug` dal settings array.

5. **Motore Rendicontazione GovPay (Luglio 2026)**:
   - Nuovo lavoro `rendicontazione-govpay` (worker, ex `cron_rendicontazione_govpay.php`) processa i flussi bancari non rendicontati (`flussi_rendicontazioni`, solo `is_govpay=1`): instrada ogni pendenza GovPay verso smarcatura automatica (`GIL_MANUALE`/`AUTO_ESTERNO`), smarcatura manuale operatore (`IN_ATTESA_CONFERMA`), o handoff a gestionale legacy (`GERI`/`DILAZIONE`) via ponte HTTP esterno.
   - Instradamento: IUV con prefisso configurabile (default `GIL`, `rendicontazione.iuv_prefix_gil`) = pendenza GIL — se la tipologia ha un gruppo assegnato in `rendicontazione_gruppo_tipologie` con modalità `NOTIFICA_E_SMARCATURA`, va in vista dedicata `/rendicontazione/da-confermare`; altrimenti auto. IUV non-GIL: match su `rendicontazione_regole_esterne` (pattern `IUV_PREFIX` o `ID_APP_AGID`, longest-match) verso i due handler legacy noti (Geri, Dilazione — gli altri script storici `gitt.php`/`sportello.php`/`massivi.php` sono deprecati, non riportati).
   - Ponte legacy: `scripts/legacy-bridge/rendicontazione_bridge.php`, script standalone (nessuna dipendenza da `App\`) da copiare **a mano** sul server legacy (`servizi.comune.montesilvano.pe.it`) — non fa parte della pipeline Docker/CI di GIL. Token Bearer condiviso configurato in Impostazioni → Rendicontazione (`rendicontazione.bridge_url`/`bridge_token`, cifrato) e hardcoded nello script deployato.
   - Esito GERI è best-effort (il connector legacy non ha un contratto di ritorno affidabile): si considera riuscita l'assenza di eccezioni, con cap tentativi configurabile (`rendicontazione.geri_max_tentativi`) per limitare il rischio di doppie registrazioni. DILAZIONE ha esito verificabile (righe SQL affette).
   - Notifica App IO al cittadino tentata su ogni transizione a `GESTITO` (sia dal motore automatico che dalla conferma manuale via `RendicontazioneEngineService::tentaNotificaAppIoPerRiga()`), idempotente tramite `rendicontazione_appio_stato` (`PENDING`/`INVIATO`/`ERRORE`/`NON_APPLICABILE`).
   - UI: tab "Rendicontazione" in Impostazioni (settings motore + CRUD regole esterne), sezione "Rendicontazione" nella schermata modifica-gruppo (tipologie + modalità per gruppo), vista dedicata `/rendicontazione/da-confermare` per gli operatori.

6. **Integrazione Sentry/GlitchTip (Agosto 2026)**:
   - `App\Monitoring\SentryReporter::init(?suiteOverride)` — punto unico init SDK `sentry/sentry`. No-op se `SENTRY_DSN` vuoto/assente (bootstrap-only, in `.env`, non `SettingsRepository` — serve prima di ogni altra config). `SENTRY_ENVIRONMENT` distingue le istanze/deployment; tag `suite` (backoffice/frontoffice/cron-*) distingue il servizio nello stesso progetto GlitchTip.
   - Hook: backoffice (`web.php` `setDefaultErrorHandler`), frontoffice (`captureLastError()` da shutdown function, MAI `set_exception_handler` — cambierebbe l'UX errore), worker (`bin/worker`: `SentryReporter::init('worker')`; ogni giro/riga `massive` in scope con tag `suite` del lavoro; eccezioni di giro catturate da `JobRunner`). `App\Logger::error()/warning()` forwardano sempre a Sentry (nessun filtro per severità — vedi sotto).
   - **Non sopprimere errori per severità/livello**: Sentry serve a vedere gli errori, non a nasconderli — solo i dati PII vanno nascosti (`scrubSensitiveKeys` su `extra`/query string, `request.data` POST rimosso del tutto perché `send_default_pii=false` non lo copre). Un filtro `error_types`/severità fu aggiunto e poi rimosso su richiesta esplicita in questa stessa sessione — non reintrodurlo.
   - GlitchTip self-hosted (provincia di Pescara), API compatibile Sentry `/api/0/...`. MCP server community `@vitaliypanait/sentry-self-hosted-mcp` configurato per parlarci (scope user, non nel progetto).
   - **Gotcha MCP GlitchTip**: `get_issue`/`get_issue_with_stacktrace`/`get_latest_event` accettano solo pk numerico globale, MAI lo short-id tipo `GOVPAY-GIL-9` (404 sempre) — risolvere il pk chiamando `get_issue` con interi crescenti (list_issues non lo espone), o bypassare del tutto con curl diretto su API (org slug `provincia-di-pescara`, token Bearer da Settings → Auth Tokens). Il tool MCP inoltre non espone `extra`/`context` dell'evento (dove sta il messaggio errore reale, es. `context.context.error`) — per quello serve sempre curl su `/api/0/projects/provincia-di-pescara/<project>/events/<event_id>/`. Chiamate `get_issue` in parallelo durante il brute-force pk vanno in 403 (rate limit) — farle sequenziali.

## Configurazione: DB vs .env

`App\Config\Config::get('ENV_KEY')` punto unico di lettura. Priorità:
1. Tabella `settings` in DB (sezioni: `entity`, `backoffice`, `frontoffice`, `govpay`, `pagopa`, `ui`) — valori sensibili cifrati con `APP_ENCRYPTION_KEY` via `App\Security\Crypto`
2. `config.json` (bootstrap keys, letto da `ConfigLoader`)
3. Default come secondo argomento

~60 variabili ex-.env ora in DB. Obbligatorie in `.env` solo variabili bootstrap (credenziali DB, `MASTER_TOKEN`, `APP_ENCRYPTION_KEY`).

## Autoloading e namespace PHP

Namespace `App\` mappato su **due** source roots:
- `app/` — librerie condivise (Config, Database, Security, Services, Logger)
- `backoffice/src/` — controller, middleware, auth backoffice

Frontoffice non usa Composer/autoload proprio: carica via `require` le classi condivise da `app/`.

## Route backoffice

Tutte le route Slim 4 del backoffice sono definite in un unico file: `backoffice/src/routes/web.php`. Contiene anche la registrazione di Twig e i global Twig (`app_debug`, ecc.).

## Flusso request backoffice

```
index.php → bootstrap/app.php → Slim App
  Middleware stack (LIFO order):
    ErrorMiddleware (aggiunta per ultima, eseguita per prima)
    CurrentPathMiddleware (popola current_user da sessione)
    SessionMiddleware → FlashMiddleware → SetupMiddleware → AuthMiddleware
  → Route → Controller → GovPay/pagoPA client (via vendor/)
```

`/api/*` pubblico (autenticazione Bearer `MASTER_TOKEN`) per chiamate interne da **frontoffice** (sidecar).

## Flusso request frontoffice (sidecar)

Il frontoffice è un monolite PHP (`frontoffice/public/index.php`, routing via array). **Non** usa Slim — routing funzionale con closure.

```
Cittadino → Apache → frontoffice/public/index.php
  → frontoffice_backoffice_api() / frontoffice_backoffice_api_stream()
      ↓ HTTP Bearer MASTER_TOKEN verso http://backoffice
  → backoffice /api/frontoffice/* (FrontofficeApiController)
      ↓
  → GovPay API / pagoPA API / DB
```

Il frontoffice gestisce autonomamente: sessione PHP, autenticazione OIDC esterna (Authorization Code + PKCE), CSRF, whitelist sessione per il carrello, validazione form (CF, importo, bollo), generazione token firmati HMAC per link pubblici. Tutto il resto passa dal backoffice.

## Migrazioni DB

File SQL in `migrations/` (numerati `003_...sql` → `038_...sql`), applicati all'avvio del **solo backoffice** (`docker-setup.sh` → `backoffice/bin/run-migrations.php` → `App\Database\MigrationRunner`); l'immagine `db` non ha script di init.

- **Registro** `gil_schema_migrations` (filename, checksum sha256, applied_at), creato dal runner: si eseguono solo i file non registrati, in ordine naturale. Mai modificare un file già rilasciato: con checksum diverso NON si riesegue (solo avviso). Correzioni = file nuovo.
- **Regola stretta**: il primo file che fallisce ferma tutto, non viene registrato, exit 1 → `docker-setup.sh` esce, backoffice mai healthy (crash loop per restart policy), frontoffice/worker non partono. Rollback = `APP_VERSION` precedente + restore del dump.
- **Bootstrap** (registro assente, primo avvio dopo l'introduzione): su DB con dati (`users` non vuota) tutti i file rigirano tollerando gli errori come il vecchio runner (riga `errore tollerato`) e vengono registrati; su DB senza dati (installazione nuova) regola stretta. Verificato 2026-11-24: oggi tutte le 37 migrazioni sono idempotenti su MariaDB 11.
- **Backup pre-migrazione**: se ci sono file pendenti e `users` ha righe, dump (`App\Database\DatabaseDumper`, stesso formato del backup manuale) in `gil_backups/pre-migrazione/<Ymd-His>-<versione>.sql.gz` (+ `.key`), ultimi `MIGRATION_BACKUP_KEEP` (default 3). Stessi file pendenti = stesso dump riusato (in crash loop la rotazione non toglie il dump pulito). Backup fallito → nessuna migrazione, exit 1. `MIGRATION_BACKUP=skip` solo emergenza (disco pieno). I test DB (`DbTestCase`, `MigrationsFromScratchTest`) lanciano il runner con `skip`.
- Le migrazioni devono restare idempotenti (`IF NOT EXISTS`, `INSERT IGNORE`): il bootstrap le rigira tutte.

## Test end-to-end (Playwright)

`e2e/` (TypeScript, `@playwright/test` pinnato = tag immagine `mcr.microsoft.com/playwright` nel `e2e/docker-compose.e2e.yml`, `run.sh` controlla che coincidano). Stack: `docker-compose.yml` + override immagini + `e2e/docker-compose.e2e.yml` (progetto `gil-e2e`, GovPay/pagoPA finti `tests/Fakes/GovPay` + Prism, IdP OIDC finto `tests/Fakes/Oidc` con i path pa-sso-proxy `/OIDC/*` e PKCE verificato — mock-oauth2-server non va: espone `/authorize` —, Mailpit, mai il worker). Flussi in ordine sullo stesso DB: `01-setup` (wizard) → `02-operatore` (tipologia sintetica `TEST_SERVIZIO` seminata da `run.sh`) → `03-cittadino` (accesso libero) → `04-oidc` (l'operatore attiva OIDC da Impostazioni, il cittadino entra e vede le sue pendenze) → `05-mail`; ogni file chiude con `unmatched()` vuoto (endpoint GovPay nuovo → aggiungerlo al finto). Browser ermetico: importare `test`/`expect` da `e2e/tests/support/test.ts` (mai da `@playwright/test`), che interrompe ogni richiesta verso host fuori dallo stack (es. Google Fonts di `assets/css/tokens.css`): in CI harden-runner blocca l'egress e la connessione appesa teneva `page.goto` in attesa di `load` fino al timeout; contesti creati a mano → `isolate(context)`. Locale: `E2E_IMAGES_FILE=<override con image:> bash e2e/run.sh` (`E2E_KEEP=1` lascia lo stack attivo, `E2E_GREP` filtra); immagini locali con `docker build --target runtime-backoffice|runtime-frontoffice`. Le modifiche al codice NON entrano senza rebuild dell'immagine.

**Accessibilità (gate) e ZAP (report-only)** nel job `e2e`: `07-accessibilita.spec.ts` + `09-accessibilita-frontoffice.spec.ts` (helper e gate in `e2e/tests/support/axe.ts`; la 09 copre le pagine frontoffice raggiunte con azioni — anteprima/errori avviso, form spontaneo, bollo e bollettino, esiti checkout, 404/accesso negato, dettaglio pendenza OIDC —, vista 390×844 con menu e lingua aperti, e il pagamento di un avviso solo da tastiera: skip link «Salta al contenuto» al primo Tab e indicatore di focus su ogni elemento) (`@axe-core/playwright` versione esatta, tag `wcag2a/wcag2aa/wcag21a/wcag21aa`) analizza le pagine principali di frontoffice (anche area personale via OIDC) e backoffice e scrive `e2e/a11y-report/axe-summary.md` (per pagina: nodi per impatto + id regole) e il JSON per pagina (`e2e/a11y-report/<pagina>.json`, nodi con selettore e colori) anche come allegato; **gate: violazioni `critical`/`serious` fanno fallire il test** (dal 2026-11-24 zero su tutte le pagine), moderate/minori solo nel report. Contrasto: i token testo (`--text-muted`, `--bo-ink-3`, `--fg-3`, `--ms-info`, `--ms-success`, `--ms-warning`, `--ms-danger`) sono tarati per ≥ 4,5:1 anche su sfondi chiari/`*-bg`; colori impostati da JS sulla sidebar scura (`#0f1f36`) vanno verificati a parte (axe li vede solo se lo stato compare durante il test, es. "GovPay offline"). `aria-label` su elementi con testo visibile → WCAG 2.5.3 (`label-content-name-mismatch`): usare testo `visually-hidden`/`sr-only` di contesto invece di `aria-label`. `E2E_ZAP=1` (job `e2e`) dopo Playwright esegue `zap-baseline.py` (servizio `zap`, profilo `zap`, `ghcr.io/zaproxy/zaproxy` per digest, solo passivo + spider 1 min, `-silent` = niente richieste verso internet) su `http://frontoffice/` e `http://backoffice/login`, report in `e2e/zap-report` (artifact `axe-zap` 7 giorni + conteggi per rischio nel summary); l'esito di ZAP non cambia l'exit code. Regole ignorate in `e2e/zap-rules.tsv`, ognuna col motivo (oggi solo 10096 Timestamp Disclosure = `?v=<mtime>` degli asset). Dopo il fix header del 2026-11-24 restano solo gli avvisi Medium CSP 10055 (`unsafe-inline` script/stili, `form-action` assente), voluti e documentati sotto "Header di sicurezza / CSP". Baseline del 2026-11-24 (immagini da main): axe 0 critiche, nodi gravi `color-contrast` e `label-content-name-mismatch` su tutte le pagine; ZAP Medium CSP assente (fo+bo) e "Absence of Anti-CSRF Tokens" (bo, form login: falso positivo, token iniettato da `csrf-guard.js`), Low `X-Powered-By`, `Server` con versione, cookie backoffice senza HttpOnly/SameSite.

**Test di carico** (`load-test.yml`, solo `workflow_dispatch`: input `version` tag GHCR default `latest`, `vus` default 10, `duration` default `2m`, validati con regex): `E2E_LOAD=1 e2e/run.sh` esegue i soli flussi `@pre-upgrade` (dati) poi k6 (`grafana/k6` per digest, servizio `k6` profilo `load`, `load/scenari.js`), exit = k6. Scenari: `pagine` (VU costanti: fo `/`, `/pagamento-spontaneo`, `/guida`, bo `/login`) e `ricerca_avviso` a **4/min** (GET form + POST con `_csrf`): sopra i rate limit del frontoffice (10/min per IP, 5/min per coppia CF+avviso) risponderebbe "troppe richieste" — non alzarlo senza `TRUSTED_PROXIES`/IP diversi. Soglie in `options.thresholds` (errori < 1%, p95 < 800 ms, check > 99%; iniziali, da tarare), numeri nel summary, `summary.json` nell'artifact `load-report` (30 giorni). Variabili `LOAD_VUS`/`LOAD_DURATION`, **mai `K6_VUS`/`K6_DURATION`**: sono opzioni native di k6 e sostituiscono gli scenari ("env level configuration overrode scenarios"). Target solo i servizi della rete compose, mai la produzione. Riferimento locale 2026-11-24 (10 VU, 1 min): 35 req/s, p95 41 ms, 0% errori.

**Test di aggiornamento** (job `upgrade` di `docker-publish.yml`, bloccante come `e2e`, stessa condizione `code_changed`): `E2E_UPGRADE_FROM_FILE=<override release precedente> E2E_IMAGES_FILE=<nuove> e2e/run.sh`. Fase 1 con le immagini dell'ultima release non pre-release (`scripts/ci/previous-release.sh <tag>`, per tag GHCR) e i flussi `@pre-upgrade` (01 wizard, 02 operatore); conteggi di `users`/`settings`/`entrate_tipologie`/`gil_jobs`; fase 2 `up -d --no-deps db backoffice frontoffice` con i digest nuovi (volumi e finti tenuti), poi: log migrazioni senza `ERRORE` **né `errore tollerato`** (il bootstrap del registro tollera, il test no: una migrazione nuova rotta passerebbe inosservata al primo rilascio col registro), `post-deploy-check` exit 0, dump in `/backups/pre-migrazione` ripristinato in `restore_check` con gli stessi conteggi (solo se c'erano migrazioni da applicare: da una release con il registro e senza migrazioni nuove `migrazioni: 0 da applicare` e nessun backup, corretto), flussi `@post-upgrade` (03, 04, `08-upgrade` ignorato fuori da `E2E_UPGRADE=1`). Tag nei titoli dei test (`@pre-upgrade`/`@post-upgrade`) = selezione delle fasi: rinominare un test senza il tag lo toglie dal test di upgrade. I flussi di fase 1 sono quelli del repo corrente eseguiti sulla release precedente: un cambio di UI nel wizard/inserimento pendenza va fatto compatibile o la fase 1 fallisce fino al rilascio successivo.

## Test

`phpunit.xml` nella root (bootstrap `vendor/autoload.php`, suite `app` su `tests/`: Database, Monitoring, Security, Services, `LoggerTest`). Esecuzione: `php vendor/bin/phpunit` (in CI dal job `build-test`, solo in merge queue: sulla PR non gira, lanciarlo in locale prima del push). Test dei client generati: `cd govpay-clients/generated-clients/pendenze-v2/pendenze-client && vendor/bin/phpunit`.

Test DB (gruppo `db`, saltati in silenzio senza `DB_HOST`): solo MariaDB usa-e-getta, mai lo stack reale (`DbTestCase` rifiuta la porta 3306): `DB_HOST=127.0.0.1 DB_PORT=3307 DB_NAME=appdb DB_USER=appuser DB_PASSWORD=apppass BACKOFFICE_DB_USER=appuser php -d extension=pdo_mysql -d extension=curl vendor/bin/phpunit`. **Integrazione** (gruppo `integration`, `tests/Integration/`, job `integration-tests` solo in coda; escluso da `build-test` con `--exclude-group integration`): `IntegrationTestCase` (estende `DbTestCase`) esegue l'app Slim reale in-process (`bootstrap/app.php` + `routes/web.php`, sessione senza cookie, postazioni con `useSession()`) con GovPay/pagoPA finto `tests/Fakes/GovPay/router.php` (`php -S` avviato da `Tests\Support\FakeGovPayServer`, stato su file, prefissi `/backoffice` `/pendenze` `/pagamenti` `/checkout` = settings URL). Ogni chiamata non prevista finisce in `unmatched()` e fa fallire il test: endpoint nuovo → aggiungerlo al router con test in `tests/Fakes/FakeGovPayServerTest.php`, mai stub nel test. Locale: stessi env del gruppo `db` + `vendor/bin/phpunit --group integration`. Fixture **sempre sintetiche** (es. CF `RSSMRA80A01H501U`, IUV `0000…1`), mai valori presi da dump di produzione: repo pubblico, history già riscritta una volta (2026-11-02) per togliere dati reali dai test.

Note: `App\Security\SignedLink` firma i link pubblici frontoffice (HMAC, `FRONTOFFICE_LINK_SIGNING_KEY`). `App\Services\MassivoCsvParser::cleanImportoRaw()` normalizza gli importi CSV: decimale = ultimo tra `,`/`.`, gli altri migliaia (`1.234,56`, `1,234.56`); un solo separatore + esattamente 3 cifre (`1.234`) = migliaia (in euro non esistono 3 decimali). Proprieta' in `MassivoCsvParserPropertyTest`.

## Lavori periodici (worker)

Gli ex demoni `scripts/cron_*.php` girano come **lavori** nel container `worker` (servizio compose `worker`, stessa immagine del backoffice, `php bin/worker gil:worker`), **in parallelo come i vecchi demoni**: `gil:worker` è un supervisore (`WorkerSupervisor`, resta PID 1) che avvia un processo PHP figlio per gruppo di lavori (`bin/worker gil:worker:job <gruppo>`, gruppi = `JobCatalog::processGroups()`: ogni lavoro da solo, `mapping` + `mapping-discovery` nello stesso processo come nel vecchio script) e uno per la coda `massive` (`gil:worker:massive`). Ogni figlio = `WorkerKernel` limitato a un `WorkerScope`: Symfony Scheduler (tick 5 s, solo i suoi lavori) + Messenger su MariaDB (`messenger_messages`: code `jobs.<name>` = "esegui ora" per lavoro, `massive` = righe pendenze massive). Un giro lungo di un lavoro (es. `biz` con arretrato) non blocca gli altri. Nessun `docker exec`, PID file, stop file o `.autostart` a runtime. Codice: `app/Services/Jobs/` (`WorkerSupervisor`, `WorkerKernel`, `WorkerScope`, `JobCatalog`, `JobRunner`), controllo UI `App\Services\Jobs\JobControl`.

- **Supervisore**: attende DB/tabelle/colonne (`WorkerKernel::REQUIRED_TABLES`/`REQUIRED_COLUMNS`), poi UNA volta import `.autostart`, spostamento della vecchia coda `jobs` (worker sequenziale ≤ 1.7.x) sulle code per lavoro (`drainLegacyManualQueue`), pulizia storico (poi ogni 24 h); quindi avvia i figli (`proc_open` con argv, niente shell; stdout/stderr ereditati, righe con prefisso `[worker:<gruppo>]`/suite). Figlio morto (crash, kill) → riga + riavvio dopo 5 s raddoppiati fino a 60 s (reset se era vivo ≥ 60 s). SIGTERM/SIGINT → inoltrato (SIGTERM) a ogni figlio, nessun riavvio, ognuno finisce il batch corrente ("processo arrestato."), poi "worker arrestato.". `ps` nel container: 1 supervisore + 10 figli (9 gruppi + massive).
- **Avanzamento / visibilità**: la riga `gil_job_runs` nasce all'AVVIO del giro (`status='running'`, `finished_at` NULL — migrazione `038`) ed è aggiornata dopo ogni batch (contatori + `total_items`/`remaining_items`), chiusa a fine giro (stessa riga). Totale = coda all'avvio (`CountsRemaining::remaining()`, COUNT che rispecchia la query di selezione del lavoro; `ragioneria`/`mapping-discovery` null), mai sotto fatto + restanti. Giro silenzioso → riga eliminata (nessuno storico per i giri a vuoto); coda nota e vuota → nessuna riga `running` (nessun INSERT/DELETE ogni 15 min). Righe `running` lasciate da un processo ucciso → chiuse come `error` "Interrotto…" appena il lock del lavoro è ripreso. stdout: `giro avviato: N da elaborare`, una riga per batch che prosegue (`batch 12: +100 (ok 98, saltati 0, errori 2) — elaborate 1200/5400, restanti 4200`), riepilogo con durata; mai URL/corpi/PII. `biz` (50) e `tefa` (500) limitano gli elementi per `runOnce` (prima un batch = tutto l'arretrato: nessun avanzamento e lock non rinnovato oltre il TTL).

- **Stato in DB**: `gil_jobs` (flag `enabled`, `next_run_at`, ultimo giro/esito; riga marker `__import__`), `gil_job_runs` (un giro: batch, elaborati/ok/saltati/errori, esito, manuale), `gil_job_run_errors` (righe in errore per giro: solo ref + motivo, mai URL/corpi upstream). Tabelle da migrazione `036`; il backoffice applica le migrazioni all'avvio, il worker parte dopo backoffice healthy e attende DB/tabelle.
- **UI**: Backoffice → Funzioni avanzate → **Cron / Servizi** (`/funzioni-avanzate/cron`): attiva/pausa (`POST {job}/enabled`, effetto entro un batch), esegui ora (`{job}/run` → `WorkerKernel::enqueueManualRun()` sulla coda `jobs.<name>`, consumata dal processo del lavoro anche mentre altri lavori girano; rifiutato se già in coda, anche sulla coda legacy `jobs`; con un giro DELLO STESSO lavoro in corso parte al termine), card con giro in corso (fatto/totale + barra, `JobControl::statuses()['current_run']`, solo con lock tenuto), log = ultimi `gil_job_runs` (riga `IN CORSO` con barra testuale) + errori (niente tail stdout, pannello aggiornato ogni 10 s), rescan ragioneria (setting `backoffice.ragioneria_rescan_richiesto`, consumato dal giro che parte davvero). "In esecuzione" = lock `job:<name>` valido in `lock_keys` (dopo un kill -9 resta fino a 900 s). Services Hub in home (superadmin) usa gli stessi endpoint. Azioni pagina Cron: admin + superadmin.
- **CSRF**: tutte le POST di controllo lavori (Cron, report TEFA, reset errori Biz, riprova massive) richiedono `csrf_token` via `App\Security\JobControlCsrf` (sessione `cron_csrf`, Twig `job_csrf_token()`); JSON → 403, form → flash + redirect.
- **Autostart**: al primo avvio il worker importa **una sola volta** i vecchi `daemon-<slug>.autostart` dal volume `cache` (montato `:ro`) in `gil_jobs.enabled`, poi scrive il marker `__import__`: un lavoro messo in pausa dopo non torna attivo al riavvio. Volume `cache` obbligatorio (directory assente = nessun import, si riprova al prossimo avvio).
- **UN SOLO container worker** (mai `replicas`/scale; il parallelismo è dentro il container, un processo per lavoro): lock per lavoro `job:<name>` TTL 900 s < durata massima giro 1800 s (`JobRunner::MAX_RUN_SECONDS`, rinnovato tra batch) garantisce un solo giro per lavoro; un solo consumatore `massive` (retry send/reject non atomico → due consumatori = doppie PUT GovPay). Lavori diversi ora girano davvero in concorrenza (come i vecchi demoni): bulk UPDATE che possono collidere sulle stesse tabelle → `Connection::retryOnDeadlock()`.
- **Stop**: `stop_signal: SIGTERM` + `stop_grace_period: 60s` nel compose sono necessari — l'immagine php:apache dichiara `STOPSIGNAL SIGWINCH` (stop graceful Apache), che il worker ignora: senza, ogni stop/restart aspetta la grazia e poi kill a metà batch. Con SIGTERM il supervisore lo inoltra ai figli, ognuno finisce il batch corrente, poi esce ("worker arrestato."). Un batch più lungo della grazia (60 s) viene ucciso: il giro resta `running` e viene chiuso come interrotto al giro successivo.
- **Immagini vecchie** (senza `bin/worker`, prod con `APP_VERSION` fisso + compose da main): il command del worker è una guardia `sh -c` che stampa "immagine senza bin/worker, nessuna azione" e resta in attesa (trap TERM, niente exit → niente crash loop); i demoni girano ancora nel backoffice via `.autostart`. Le immagini nuove non avviano più demoni in `docker-setup.sh`. CI: `scripts/smoke-stack.sh` (job smoke di `docker-publish.yml` con `SMOKE_WORKER=new`, `compose-compat.yml` con `auto`) verifica worker healthy, 0 riavvii, www-data senza capability/porte, marker `__import__` (immagine nuova) o riga di attesa (vecchia).
- **Hardening worker**: `user: www-data`, solo `*hardening` (cap_drop ALL, nessun cap_add, nessuna porta), `read_only` + tmpfs `/tmp`/`storage/logs`/`storage/tmp`, env allineato al backoffice con `APP_SUITE=worker` ma senza `MASTER_TOKEN` (nessun lavoro lo legge: se un lavoro nuovo ne ha bisogno, riaggiungerlo esplicitamente), `cache:ro` + `gil_certs:ro`. Healthcheck superficiale (PID 1 = supervisore `bin/worker` o attesa): un figlio bloccato ma vivo non lo rende unhealthy (un figlio morto viene riavviato dal supervisore) — segnale reale = "Ultimo giro / Prossimo" e giro in corso in UI. Circuit breaker GovPay (`backoffice/storage/tmp`) per container: worker e web non condividono lo stato; nel worker è condiviso dai processi figli (conteggio fallimenti sotto `flock` su `govpay_circuit_breaker.json.lock`, scrittura via rename atomico). Cache settings (`SettingsRepository`), connessioni DB e scope Sentry sono per processo.
- **Sentry**: suite `worker` per ogni processo (supervisore e figli, `SentryReporter::init('worker')`); durante un giro la suite del lavoro (`JobRunner::suiteFor`, nomi dei vecchi demoni: `cron-biz-scanner`, `cron-tefa-scanner`, `cron-mapping-pendenze`, `cron-vocab-mapping`, `cron-govpay-debitore-scanner`, `cron-ragioneria`, `cron-rendicontazione-govpay`, `cron-pendenze-massive`; `mapping-discovery` = `cron-mapping-pendenze` (girava dentro lo stesso script)).

| Lavoro (`gil_jobs.name`) | Ex script | Intervallo coda vuota | Dipende da |
|---|---|---|---|
| `ragioneria` | ex `cron_ragioneria.php` (rimosso) | 30 min | GovPay API |
| `biz` | ex `cron_biz_scanner.php` (rimosso) | 15 min | Biz Events API |
| `tefa` | ex `cron_tefa_scanner.php` (rimosso) | 15 min | biz_ricevute (`tefa_enabled`) |
| `mapping` (+ `mapping-discovery` ogni 60 s, stesso interruttore) | ex `cron_mapping_pendenze.php` (rimosso) | 15 min | biz + (tefa) |
| `vocab` | ex `cron_vocab_mapping.php` (rimosso) | 15 min | L1 |
| `govpay-debitore` | ex `cron_govpay_debitore_scanner.php` (rimosso) | 15 min | GovPay API |
| `rendicontazione-govpay` | ex `cron_rendicontazione_govpay.php` (rimosso) | `rendicontazione.scan_interval_minuti` (default 15) | GovPay API, ponte legacy |
| `pendenze-massive` | ex `cron_pendenze_massive.php` (rimosso) | 15 min | GovPay API (coda `massive`) |
| `ebollo` | — (nuovo, migrazione 039 lo abilita) | 15 min | pagopa-mbd-service v2 |

Un giro ripete i batch finché c'è lavoro (cap 1000 batch / 1800 s, poi riparte subito); configurazione mancante → giro vuoto (`IdleJob`) o giro in errore, come facevano gli script. Errore → `gil_job_runs` con esito `error` + Sentry, prossimo giro a intervallo normale.

### Dettaglio lavori

**`ragioneria`** — Sincronizza flussi rendicontazione da GovPay API → `flussi_rendicontazioni`. Primo giro: scan completo dalla data configurata (`backoffice.ragioneria_scan_da`); giri successivi: finestra scorrevole `MAX(data_flusso) − 15 giorni`. Rescan forzato: bottone in Cron / Servizi (non più `/tmp/cron-rescan-ragioneria`).

**`biz`** — Per ogni IUR non-GovPay in `flussi_rendicontazioni` con `biz_stato = 'PENDING'`: chiama pagoPA Biz Events API e salva i dati ricevuta in `biz_ricevute` (`stato = 'PROCESSED'`). Primo motore della pipeline pendenze esterne. Motivo errore: solo HTTP status + `title` ProblemJson (`BizScannerService::apiErrorReason()`).

**`tefa`** — Legge `biz_ricevute` (PROCESSED, non ancora in `tefa_ricevute`) e classifica ogni IUR come TEFA (`stato = 'PROCESSED'`) o non-TEFA (`stato = 'SKIPPED'`). Non chiama Biz Events. Giro vuoto se `tefa_enabled` non è true.

**`mapping`** — L1 mapping: bulk assign `fornitore` per ogni pattern attivo (longest-prefix-first), poi PENDING rimanenti → `NO_MATCH`. Discovery pattern IUV nel lavoro `mapping-discovery` ogni 60 s (di fatto solo 5-char, vedi "Discovery pattern L1").

**`vocab`** — L2 mapping. Prende pendenze con `mapping_stato = 'PROCESSED'` e `vocab_stato = 'PENDING'`: longest-prefix match sul pattern IUV, poi scan keyword vocab (priorità DESC) sulla descrizione Biz. Assegna `cod_entrata` da keyword o da fallback del pattern. Se nessun match: `vocab_stato = 'NO_MATCH'`.

**`pendenze-massive`** — Il lavoro prende in carico (claim atomico, `claimed_at`/`claim_token`) le righe `PENDING` a batch di 50 e accoda un messaggio per riga sulla coda `massive`; la PUT GovPay la fa il gestore del messaggio (`ProcessMassiveRowHandler`), con `idPendenza` salvato prima della PUT. Errori transitori (rete, 5xx) → 3 retry Messenger a 30 s ×2 (30/60/120 s) sullo stesso `idPendenza`; 4xx → `ERROR` subito con status + campi ProblemJson. "Riprova" (dettaglio lotto, `POST /funzioni-avanzate/cron/pendenze-massive/{rowId}/retry`) solo su righe `ERROR` già prese in carico, riusa l'`idPendenza` salvato (righe scartate all'import: "non riprovabile"). Claim più vecchi di 1 h rimessi in coda. In pausa i messaggi in coda rilasciano la riga a `PENDING` invece di elaborarla, ed "esegui ora" è disabilitato.

**`govpay-debitore`** — Per ogni IUR GovPay (`is_govpay=1`) in `flussi_rendicontazioni` senza entry in `biz_ricevute` (o con `ERROR` più vecchio di 60 min): chiama GovPay Backoffice API `GET /pendenze/{id_a2a}/{id_pendenza}` e salva `soggettoPagatore.identificativo/anagrafica` + `causale` in `biz_ricevute` come `PROCESSED`. 404 → `NOT_FOUND` (definitivo, mai ritentato); altri errori → `ERROR`, ritentato dopo 60 min (escluso da "Reset errori Biz"). Batch da 100 con 1 s tra chiamate. Consente al CSV ragioneria di includere CF/nominativo debitore anche per pendenze interne.

**`ebollo`** — Marche da bollo @e.bollo 2.0: a ogni giro scadenza locale (`IN_ATTESA` oltre `pagopa.ebollo_giorni_validita` → `SCADUTA`), righe `CREATA` orfane da oltre 1 h → `ERRORE`, retention (`pagopa.ebollo_retention_mesi`, default 24: azzera email/nominativo/ricevuta); poi verifica `getPaymentReceiptsV2` delle `IN_ATTESA` dovute con backoff per età (15 min nelle prime 2 h, 60 min fino a 48 h, poi 6 h), batch 50, 1 s tra chiamate, stop su 429. Gate solo su configurazione client (non su `ebollo_mode`: i NAV già creati vanno verificati anche tornando a legacy). `ebollo_richieste` non è in `WorkerKernel::REQUIRED_TABLES` (tabella assente = solo questo lavoro in errore).

**`rendicontazione-govpay`** — Motore rendicontazione GovPay (vedi sezione dedicata sotto). Per ogni riga `is_govpay=1` in `PENDING`/`ERRORE` (finestra `rendicontazione.max_giorni_retry`): instrada verso smarcatura automatica, smarcatura manuale operatore, o handoff al ponte legacy (Geri/Dilazione). Digest email (operatore + admin) inviato dopo N giri consecutivi senza righe nuove (`rendicontazione.scansioni_quiete_soglia`), non ad ogni giro.

## Mapping Pendenze Esterne (L1 + L2)

Pipeline obbligatoria per ogni pendenza esterna (`is_govpay = 0`) prima che possa essere analizzata nel mapping:

1. **Motore Biz** (lavoro `biz`): `biz_ricevute.stato = 'PROCESSED'`
2. **Motore TEFA** (lavoro `tefa`, solo se `tefa_enabled = true`): `tefa_ricevute.stato = 'SKIPPED'`
3. **L1** (lavoro `mapping`): assegna `fornitore` via prefisso IUV → `mapping_stato = 'PROCESSED'` oppure `'NO_MATCH'`
4. **L2** (lavoro `vocab`): assegna `cod_entrata` via keyword → `vocab_stato = 'PROCESSED'` oppure `'NO_MATCH'`

Una pendenza è `NO_MATCH` solo se ha completato l'intero giro (1 → 2 → 3). Tutte le query di analisi/statistiche usano INNER JOIN con `biz_ricevute` (e `tefa_ricevute` se abilitato) per escludere pendenze non ancora processate dai motori upstream.

### Discovery pattern L1 — logica a cascata

`MappingPendenzeRepository::discoverPatterns()` genera auto-pattern (`is_custom = 0`) interrogando 3 lunghezze: 5, 4, 3 char (nessuna soglia in discovery: nasce anche un pattern con count 1; la soglia ≥ 5 si applica solo al matching).

**Cosa fa davvero la cascata** (ogni livello esclude gli IUV il cui `LEFT(iuv, n)` è già un prefisso scoperto ai livelli più lunghi):
- 5-char: tutti gli IUV con `CHAR_LENGTH >= 5`, raggruppati per `LEFT(iuv, 5)`
- 4-char: siccome ogni IUV ≥ 5 char ha già formato il proprio prefisso 5-char, restano solo gli IUV lunghi **esattamente 4** char
- 3-char: per lo stesso motivo restano solo gli IUV lunghi **esattamente 3** char

Con IUV reali (17/18 cifre) quindi nascono **solo auto-pattern 5-char** (in prod 0 auto-pattern 4/3-char): i livelli 4/3 non raggruppano IUV lunghi per prefisso più corto. Pattern più corti di 5 char esistono solo come custom (UI). `transazioni_count` di un pattern 5-char = tutti gli IUV con quel prefisso; l'upsert aggiorna count/importo anche dei pattern custom omonimi (mai `is_custom`/`fornitore`/`cod_entrata`), e i pattern auto non più scoperti vengono cancellati. La soglia attiva è ≥ 5 transazioni (o `is_custom = 1` per bypass). Il matching L1 (demone e "Applica mapping" da UI) applica le regole attive nell'ordine di `MappingPendenzeRepository::sortForAssignment()`: prefisso più lungo prima (5 → 4 → 3 char sui PENDING/NO_MATCH rimanenti), a parità di lunghezza vince il custom (`is_custom = 1`); `transazioni_count` NON entra nell'ordine. `getRules()` resta nell'ordine di visualizzazione UI (non usarlo come ordine di matching).

Non modificare questa logica senza aggiornare anche la soglia e il rendering UI (filtri "5 char / 4 char / 3 char" in `mapping_pendenze.html.twig`).

## Servizi chiave (`app/Services/` e `app/Monitoring/`)

- **`App\Monitoring\SentryReporter`** (`app/Monitoring/SentryReporter.php`) — punto unico init SDK Sentry/GlitchTip. No-op se `SENTRY_DSN` non configurato. `init(?string $suiteOverride = null)` chiamato da bootstrap backoffice/frontoffice e da `bin/worker` (suite `worker`; l'intero giro di un lavoro, e ogni riga `massive`, gira in `\Sentry\withScope` con tag `suite` = `JobRunner::suiteFor(<slug>)`, quindi anche le catture dirette e `Logger::error/warning` portano la suite del lavoro; i nomi dei vecchi demoni sono mantenuti in `JobRunner::LEGACY_SUITES`, es. `cron-biz-scanner`, per i filtri GlitchTip). `Logger::error()/warning()` forwardano automaticamente a Sentry.
- **`GovPayClientFactory`** — punto unico per tutti i client HTTP verso GovPay Backoffice v1. Gestisce: TLS v1.2 forzato, `Connection: close`, `HandlerStack::create()` (middleware `http_errors` ripristinato: 4xx/5xx lanciano `ClientException`/`ServerException`), redirect **mai** seguiti (middleware `allow_redirects` rimosso, un 3xx torna come risposta non-2xx), retry rete con backoff+jitter solo per metodi **idempotenti** (GET/HEAD/PUT/DELETE/OPTIONS; mai POST/PATCH, né per cURL 56): cURL 35 e 56 fino a 5 retry; cURL 28 (timeout) max 2 retry e **solo se il `timeout` effettivo della richiesta è ≤ 30 s** (la PUT di creazione a 90 s NON si ritenta su 28: worker sequenziale bloccato, frontoffice scade a 30 s; subentrano retry Messenger / «riprova» sullo stesso idPendenza). Guzzle 8 (eccezioni per classe, `getHandlerContext()` rimosso → errno letto da "cURL error N:" nel messaggio): senza risposta 35 = `ConnectException`, 28 = `ConnectTimeoutException`/`NetworkTimeoutException`, 56 = `NetworkException` (nessuna è `RequestException`); con risposta parziale `ResponseTransferException`/`ResponseTimeoutException`. `getResponse()` esiste solo su `ResponseException` (mai nullable): su una `RequestException` semplice è un fatal "undefined method" — usare `instanceof ResponseException`, mai `RequestException && getResponse()`. Un `catch (RequestException)` NON prende i guasti di rete. Le PUT GovPay servono solo a creare/aggiornare pendenze (idempotenti). Circuit breaker più esterno del retry: conta una sola volta il fallimento finale. Peggior caso per riga massiva con Messenger (4 consegne): 4 PUT su cURL 28 (nessun retry factory), 24 PUT su 35/56. Hook test: opzione `retry_delay` (callable ms) in `makeBackofficeClient()`. Legge `authentication_method` da `SettingsRepository`: `basic` → Basic Auth, `ssl`/`sslheader` → mTLS con cert da `tls_cert_path`/`tls_key_path`. Tutti i controller backoffice che chiamano GovPay usano questa factory.
- **`Connection::retryOnDeadlock()`** (`app/Database/Connection.php`) — retry con backoff esponenziale+jitter (max 5 tentativi) su deadlock InnoDB (SQLSTATE 40001/1213) e lock wait timeout (1205). Usarlo per bulk UPDATE che possono collidere tra demoni concorrenti sulla stessa tabella (es. mapping L1/L2 su `flussi_rendicontazioni`).
- **`RateizzazioneService`** — logica calcolo rate (importi, scadenze, frequenze).
- **`RateizzazioneSceltaService`** — rateizzazione con rata unica a scelta (spunta in `createRateizzazione`): `<base>-RU` = documento senza `rata` (unica soluzione GovPay) + rate `<base>-R<i>`, marker `datiAllegati.rateizzazioneScelta` su tutte. Annullamento controparte SOLO in `RendicontazioneEngineService::annullaControparti()` (dopo GET pendenza, prima del routing) → ritardo 1-2 gg, doppio pagamento nella finestra accettato di proposito (warning Sentry + nota `NOTA_DOPPIO_PAGAMENTO` appesa a `rendicontazione_note` nel `finally` di `processaRigaSpecifica` — i `mark*` la riscrivono, per questo dopo — → badge "Doppio pagamento" in `dettaglio_flusso.html.twig`; niente rimborso automatico). Nessun polling dedicato: scelta deliberata, non aggiungerlo senza richiesta.
- **`BizScannerService`** / **`TefaScannerService`** — logica core dei demoni omonimi.
- **`TracciatoService`** — generazione CSV ragioneria.
- **`MailerService`** / **`AppIoService`** — notifiche cittadini.
- **`RendicontazioneRouter`** — logica pura (no I/O) di instradamento pendenza GovPay: GIL-prefix + gruppo → smarcatura manuale, non-GIL + regola `rendicontazione_regole_esterne` → GERI/DILAZIONE, altrimenti auto.
- **`RendicontazioneEngineService`** — orchestrazione motore rendicontazione: fetch pendenza GovPay, routing, chiamata ponte legacy, notifica App IO best-effort.
- **`LegacyRendicontazioneBridgeClient`** — client HTTP verso il ponte legacy (script `scripts/legacy-bridge/rendicontazione_bridge.php`, deploy manuale su server esterno). **Gotcha**: POST diretto sull'URL completo configurato (`bridge_url`), NON usare `base_uri` + path relativo vuoto — se `bridge_url` termina con un file (es. `.php`), Guzzle appende comunque `/` e rompe la richiesta.

## Sviluppo locale con override

`docker-compose.override.yml` viene caricato **automaticamente** da `docker compose` in locale (non usare in produzione). Aggiunge `build:` completo (context `.`, target `runtime-backoffice`/`runtime-frontoffice` dal `Dockerfile` root) per backoffice/frontoffice e build da `docker/db/Dockerfile` per il DB — `docker compose up -d --build` compila quindi le immagini dal sorgente locale, non usa quelle GHCR. Aggiunge anche volume mount `./debug:/var/www/html/public/debug` su backoffice e frontoffice. La directory `debug/` è ignorata da git.

**Il `worker` NON parte in locale** (`profiles: ["worker"]` nell'override): `docker compose up -d --build` non lo avvia. Motivo: il DB locale è spesso un dump di produzione e il worker eseguirebbe subito i lavori abilitati (GovPay PUT delle pendenze massive, ponte GERI/DILAZIONE, App IO ai cittadini) con i settings di prod. Mai avviarlo contro un DB ripristinato da produzione; avvio esplicito solo su DB non di produzione: `docker compose --profile worker up -d --build worker`. Il vecchio `.autostart` spostato non protegge più: l'abilitazione vive in `gil_jobs`.

## Asset frontend (`assets/`)

**Font self-hosted** (mai CDN/Google Fonts: il browser di cittadini e operatori non contatta terzi): pacchetti `@fontsource/*` (OFL) nel `package.json` di root, `docker/assets/build-fonts.sh` nello stage `asset_builder` genera `/assets/fonts/fonts.css` + woff2 (sottoinsiemi latin/latin-ext, pesi del design system), importato da `assets/css/tokens.css`. Nuovo peso/famiglia → aggiungerlo nello script. `.dockerignore` esclude `docker/` tranne `docker/assets/`. Guardia: e2e `06-asset-locali` (nessuna richiesta a host esterni, font serviti).

Librerie frontend vendored: `litepicker/` (date picker contabile), `tom-select/` (select avanzati), `css/` e `js/` (CSS/JS compilati del backoffice). Non generati da build step — aggiornare manualmente alla nuova versione se necessario.

## Generazione API client

Client PHP in `govpay-clients/` e `pagopa-clients/` sono **generati** (OpenAPI Generator, via `generate.sh`/`generate.ps1`). Non modificare a mano — rigenera dalla spec OpenAPI se necessario. Referenziati come `path` repository in `composer.json`, mirroring (non symlink) — dopo aver rigenerato/patchato l'output serve un `composer install` (con i pacchetti coinvolti rimossi da `vendor/` per forzare il re-mirror, altrimenti composer non li ricopia) per propagare le modifiche a `vendor/`.

**Post-processing automatico in `generate.sh`/`generate.ps1`** (dopo la generazione, prima della correzione `composer.json`):
1. Sostituzione `\GuzzleHttp\Utils::jsonEncode(` → `json_encode(` nativo nell'output — il template openapi-generator PHP usa ancora `Utils::jsonEncode()` (fix storico per la deprecation precedente, `\GuzzleHttp\json_encode()`, risolta upstream in openapi-generator v6.3.0), ma Guzzle 8 (in uso, con psr7 3 / promises 3) l'ha **rimosso**: fatal immediato. Nella sed tra apici singoli `'\\'` = un backslash (fino al bump a Guzzle 8 c'erano 4 backslash e la sostituzione non trovava nulla).
1b. Eccezioni Guzzle 8 nell'output: `$e->getResponse() ?` → `$e instanceof \GuzzleHttp\Exception\ResponseException ?` e `catch (ConnectException $e)` → `catch (\GuzzleHttp\Exception\NetworkException $e)` (cURL 56/timeout come `ApiException`, non eccezioni Guzzle grezze). Contratto verificato su ogni metodo di ogni client da `tests/Clients/GeneratedClientsExceptionTest.php`. Il ramo `...Async` generato chiama `$exception->getResponse()` senza controlli (bug del template, già con Guzzle 7): nessun metodo `*Async` generato è usato.
2. Verifica `php -l` su ogni file generato, fallisce l'intero script se un file non passa. Cattura un bug reale osservato: alcune spec (es. Biz Events pagoPA, proprietà `PaymentInfo.iur`) dichiarano una proprietà due volte con wire-name diverso — openapi-generator la riproduce come getter/setter PHP duplicati, `Fatal error: Cannot redeclare` al primo `class_exists()`/autoload (successo *in produzione*, non in fase di generazione: `class_exists()` autoload comunque). Se il gate fallisce, il fix è manuale: deduplicare gli array `openAPITypes`/`openAPIFormats`/`openAPINullables`/`attributeMap`/`setters`/`getters`, il costruttore, e il blocco metodi duplicato nel model — tenendo il wire-name corretto (verificare contro il formato realmente inviato dall'API, es. `IUR` maiuscolo per pagoPA Biz Events, non `iur`). Comando per scansionare tutti i client generati alla ricerca dello stesso pattern (metodo `public function` duplicato nello stesso file): `find govpay-clients/generated-clients pagopa-clients/generated-clients -path "*/lib/*" -name "*.php" -print0 | xargs -0 grep -n "public function " | sed -E 's/^([^:]+):[0-9]+: *public function ([A-Za-z0-9_]+).*/\1 \2/' | sort | uniq -c | awk '$1>1'`

## Convenzioni comunicazione e commit

Sessione usa **caveman mode** (plugin `caveman`). Regole attive:

- Risposte brevi, frammenti OK, no articoli/filler
- **Commit: usa sempre `/caveman:caveman-commit` per generare il messaggio, poi esegui `git commit`**
- Conventional Commits (`feat/fix/refactor/...`), imperativo, ≤72 char subject, body solo se non ovvio dal diff
- No "Generated with Claude Code", no emoji nei commit salvo convenzione progetto
- `/caveman:compress <file>` per comprimere file `.md` di memoria/note

Livelli: `lite` | `full` (default) | `ultra`. Cambia con `/caveman lite|full|ultra`. Disattiva con `stop caveman` / `normal mode`.