######################################################################
# STAGE 1: Asset Builder (librerie frontend da npm)
######################################################################
FROM node:lts-trixie-slim@sha256:e6bedef217677b276c591795e169840edd9096dbf13f29df8ef8d1856b8820bc AS asset_builder

WORKDIR /app

# Versioni esatte in package.json/package-lock.json (root repo): le aggiorna dependabot
# (ecosistema npm). Niente ARG di versione qui: dependabot non li vedrebbe.
COPY package.json package-lock.json ./
COPY docker/assets/build-fonts.sh /usr/local/bin/build-fonts

# --ignore-scripts: nessun postinstall di terze parti in build (supply-chain).
RUN --mount=type=cache,target=/root/.npm,sharing=locked \
    npm ci --ignore-scripts --no-audit --no-fund && \
    mkdir -p /app/dist/fontawesome /app/dist/chartjs /app/dist/litepicker /app/dist/tom-select && \
    cp -r node_modules/@fortawesome/fontawesome-free/css \
          node_modules/@fortawesome/fontawesome-free/js \
          node_modules/@fortawesome/fontawesome-free/webfonts /app/dist/fontawesome/ && \
    cp node_modules/chart.js/dist/chart.umd.js \
       node_modules/chart.js/dist/chart.umd.min.js \
       node_modules/chart.js/dist/chart.umd.min.js.map /app/dist/chartjs/ && \
    cp node_modules/litepicker/dist/litepicker.js \
       node_modules/litepicker/dist/css/litepicker.css /app/dist/litepicker/ && \
    cp node_modules/tom-select/dist/js/tom-select.complete.min.js \
       node_modules/tom-select/dist/css/tom-select.bootstrap5.min.css /app/dist/tom-select/ &&     sh /usr/local/bin/build-fonts node_modules/@fontsource /app/dist/fonts

# Risultato in /app/dist/{fontawesome,chartjs,litepicker,tom-select,fonts} -> /assets/* runtime
# (fonts: font self-hosted, nessuna richiesta a Google Fonts dal browser)


######################################################################
# STAGE 2: Composer vendor builder (solo dipendenze PHP)
######################################################################
# Versione esplicita (non solo `composer:2`): dependabot propone il bump del tag e
# dependabot-automerge.yml allinea `tools: composer:X.Y.Z` in .github/actions/php-deps/action.yml.
FROM composer:2.11.3@sha256:5b2137f112f939a92788ceb5e55f54859d9dbf467a44037cf7760bdda949f365 AS vendor_builder
WORKDIR /app
COPY --link composer.json composer.lock* ./
COPY --link govpay-clients/ ./govpay-clients/
COPY --link pagopa-clients/ ./pagopa-clients/
RUN --mount=type=cache,target=/root/.composer,sharing=locked \
    composer validate --no-check-publish --no-check-all && \
    composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction


######################################################################
# STAGE 3: Runtime (Apache + PHP) harden
######################################################################
FROM php:8.6-apache-trixie@sha256:17e914da4f48db2a395f3a9e69206cd311b2d8dfdebc802477a31a69a246ecff AS runtime-base

# System deps + PHP extensions FIRST — stable layer, cache must not be busted
# by per-commit ARGs. All volatile ARG/ENV go AFTER this RUN.
ARG DEBIAN_FRONTEND=noninteractive
# Chiave di refresh settimanale (anno-settimana ISO, passata da docker-publish.yml): senza,
# la build cache congela questo layer e `apt-get upgrade` non applica più le patch Debian
# (CVE fixabili bloccanti sul gate Trivy). Cambia una volta a settimana, non per commit.
ARG APT_REFRESH=local
RUN --mount=type=cache,target=/var/cache/apt,sharing=locked \
    --mount=type=cache,target=/var/lib/apt,sharing=locked \
    echo "apt refresh: ${APT_REFRESH}" && apt-get update && apt-get upgrade -y && apt-get install -y --no-install-recommends \
    libicu-dev libzip-dev libonig-dev \
    ca-certificates curl unzip openssl \
    && docker-php-ext-install intl mbstring pdo_mysql zip pcntl \
    && apt-get purge -y libicu-dev libzip-dev libonig-dev \
    && a2enmod ssl rewrite headers \
    && echo "ServerName localhost" >> /etc/apache2/apache2.conf \
    && printf 'upload_max_filesize=256M\npost_max_size=256M\nmemory_limit=256M\nmax_execution_time=0\n' \
       > /usr/local/etc/php/conf.d/gil-uploads.ini \
    && printf 'Timeout 3600\n' > /etc/apache2/conf-enabled/gil-timeout.conf

# Imposta la directory di lavoro subito
WORKDIR /var/www/html

# Copia vendor dal builder (strato pesante, teniamolo in alto in modo che non venga invalidato)
COPY --link --from=vendor_builder /app/vendor /var/www/html/vendor

# ----------------------------------------------------------------------
# COPIA ASSET FRONT-END
# ----------------------------------------------------------------------

RUN mkdir -p public/assets/fontawesome

# Copia librerie frontend (Fase 1, da npm)
COPY --chown=www-app:www-data --from=asset_builder /app/dist/fontawesome/ /var/www/html/public/assets/fontawesome/
COPY --chown=www-app:www-data --from=asset_builder /app/dist/litepicker/ /var/www/html/public/assets/litepicker/
COPY --chown=www-app:www-data --from=asset_builder /app/dist/tom-select/ /var/www/html/public/assets/tom-select/
COPY --chown=www-app:www-data --from=asset_builder /app/dist/fonts/ /var/www/html/public/assets/fonts/
RUN chmod -R 755 public/assets

# composer.json/lock: solo inventario delle dipendenze installate (vendor/ arriva gia' pronto
# dallo stage vendor_builder; composer non e' nell'immagine runtime e nessuno li legge a runtime).
COPY --chown=www-app:www-data composer.json composer.lock* /var/www/html/

# ----------------------------------------------------------------------
# Configurazione Finale del Server
# ----------------------------------------------------------------------

# Copia i certificati SSL
RUN mkdir -p /ssl
COPY --chown=www-app:www-data ssl/ /ssl/

# Copia i certificati di govpay se esistono
RUN mkdir -p /certificate
COPY --chown=www-app:www-data certificate/ /var/www/certificate/

# Copia lo script di setup nel container e rendilo eseguibile
COPY --link docker-setup.sh /usr/local/bin/docker-setup.sh
RUN sed -i 's/\r$//' /usr/local/bin/docker-setup.sh && chmod 755 /usr/local/bin/docker-setup.sh

# Copia e Abilita la configurazione Apache personalizzata
RUN rm /etc/apache2/sites-enabled/000-default.conf
COPY --chown=root:root --link apache/000-default-ssl.conf /etc/apache2/sites-available/000-default.conf
RUN a2ensite 000-default.conf

# Apache gira come www-data (USER sotto): run/lock dir sue. Nel compose sono tmpfs
# (read_only), qui servono per avvii senza tmpfs (docker run, CI). I log Apache dell'immagine
# ufficiale sono gia' symlink a stdout/stderr.
RUN chown www-data:www-data /var/run/apache2 /var/lock/apache2 /var/log/apache2

# Hardening Apache/PHP: niente Indexes, security headers + CSP, nessuna versione esposta
# (apache/security-headers.conf), expose_php Off e cookie di sessione sicuri (docker/php).
RUN sed -i 's/Options Indexes FollowSymLinks/Options FollowSymLinks/g' /etc/apache2/apache2.conf     && sed -i -E 's/^(ServerTokens|ServerSignature) /#&/' /etc/apache2/conf-available/security.conf
COPY --chown=root:root --link apache/security-headers.conf /etc/apache2/conf-enabled/security-headers.conf
COPY --chown=root:root --link docker/php/gil-security.ini /usr/local/etc/php/conf.d/gil-security.ini

RUN useradd -r -d /var/www -g www-data www-app

# ----------------------------------------------------------------------
# Codice Sorgente Applicativo
# ----------------------------------------------------------------------
# Copiamo il codice applicativo solo ORA. Verrà invalidato solo se modifichi i sorgenti,
# ma Apache, dipendenze, utenze e permessi resteranno cachati.

COPY --chown=www-app:www-data img /var/www/html/public/img
COPY --chown=www-app:www-data assets /var/www/html/public/assets
COPY --chown=www-app:www-data public.htaccess /var/www/html/public/.htaccess
COPY --chown=www-app:www-data app/ /var/www/html/app/
COPY --chown=www-app:www-data migrations/ /var/www/html/migrations/

# Copia la sorgente dei client generati
COPY --chown=www-app:www-data govpay-clients/ /var/www/html/govpay-clients/
COPY --chown=www-app:www-data pagopa-clients/ /var/www/html/pagopa-clients/

# ----------------------------------------------------------------------
# Variabili Volatili e File Version (IL COLLO DI BOTTIGLIA RISOLTO)
# ----------------------------------------------------------------------
# Tutto ciò che c'è da qui in giù verrà ricostruito a OGNI COMMIT. 
# Mantienilo al minimo indispensabile.

# Versione immagine iniettata a build-time dalla CI
ARG GIL_IMAGE_TAG=development
ENV GIL_IMAGE_TAG=$GIL_IMAGE_TAG

ARG GIL_VERSION_TYPE=development
ENV GIL_VERSION_TYPE=$GIL_VERSION_TYPE

ARG GIL_VERSION_LABEL=development
ENV GIL_VERSION_LABEL=$GIL_VERSION_LABEL

ARG GIL_REF_URL=
ENV GIL_REF_URL=$GIL_REF_URL

# Commit SHA iniettato a build-time dalla CI
ARG GIT_COMMIT_SHA=unknown
ENV GIT_COMMIT_SHA=$GIT_COMMIT_SHA

# Data build CI (YYYY-MM-DD): distingue i rebuild schedulati della stessa versione
ARG GIL_BUILD_DATE=
ENV GIL_BUILD_DATE=$GIL_BUILD_DATE

RUN printf '%s\n' "$GIL_IMAGE_TAG" > /var/www/html/VERSION \
    && php -r '$data = ["version" => getenv("GIL_IMAGE_TAG") ?: "development", "version_type" => getenv("GIL_VERSION_TYPE") ?: "development", "version_label" => getenv("GIL_VERSION_LABEL") ?: (getenv("GIL_IMAGE_TAG") ?: "development"), "commit" => getenv("GIT_COMMIT_SHA") ?: "unknown", "ref_url" => getenv("GIL_REF_URL") ?: "", "build_date" => getenv("GIL_BUILD_DATE") ?: ""]; file_put_contents("/var/www/html/VERSION_INFO.json", json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));'

EXPOSE 80

# Non-root: Apache (master compreso) gira come www-data e ascolta comunque su :80 grazie al
# sysctl net.ipv4.ip_unprivileged_port_start=80 del compose (namespaced, nessuna capability).
# Gli stage finali tornano a root solo per i RUN di build e rimettono USER www-data.
USER www-data
CMD ["apache2-foreground"]


######################################################################
# STAGE 4: Runtime Backoffice (Eredita tutto il caching del runtime-base)
######################################################################
FROM runtime-base AS runtime-backoffice
USER root
COPY --chown=www-app:www-data backoffice/ /var/www/html/backoffice/
COPY --chown=www-app:www-data backoffice/bin/ /var/www/html/bin/
# Worker dei lavori periodici (servizio `worker` del compose): accanto agli script di backoffice/bin.
COPY --chown=www-app:www-data bin/worker /var/www/html/bin/worker
COPY --chown=www-app:www-data scripts/ /var/www/html/scripts/
RUN ln -s /var/www/html/backoffice/src/bootstrap /var/www/html/bootstrap \
    && ln -s /var/www/html/backoffice/src/routes /var/www/html/routes \
    && ln -s /var/www/html/backoffice/templates /var/www/html/templates \
    && mkdir -p /var/www/html/backoffice/storage/logs /var/www/html/backoffice/storage/tmp \
    && touch /var/www/html/backoffice/storage/logs/app.log \
    && chown -R www-data:www-data /var/www/html/backoffice/storage \
    && chmod 2775 /var/www/html/backoffice/storage/logs /var/www/html/backoffice/storage/tmp \
    && chmod 664 /var/www/html/backoffice/storage/logs/app.log
# storage/logs e storage/tmp: www-data. Nel compose sono tmpfs (read_only); il setgid (2775)
# resta per `docker exec -u root` occasionali, che altrimenti lascerebbero file root:root.
COPY --chown=www-app:www-data --from=asset_builder /app/dist/chartjs/ /var/www/html/public/assets/chartjs/
RUN cp -r /var/www/html/backoffice/src/public/. /var/www/html/public/ || true

# Volumi: un volume nominato nuovo eredita owner/permessi della directory dell'immagine,
# niente chown a runtime (il container non e' piu' root).
RUN mkdir -p /var/www/html/public/img /var/www/certificate /backups /var/www/cache \
    && chown www-data:www-data /var/www/html/public/img /var/www/certificate /backups /var/www/cache \
    && chmod 755 /var/www/html/public/img /var/www/certificate \
    && chmod 775 /backups /var/www/cache
USER www-data


######################################################################
# STAGE 5: Runtime Frontoffice (Eredita tutto il caching del runtime-base)
######################################################################
FROM runtime-base AS runtime-frontoffice
USER root
# CSP del frontoffice senza 'unsafe-inline' negli script (sostituisce quella di security-headers.conf).
COPY --chown=root:root --link apache/frontoffice-csp.conf /etc/apache2/conf-enabled/zz-frontoffice-csp.conf
COPY --chown=www-app:www-data frontoffice/ /var/www/html/frontoffice/
RUN mkdir -p /var/www/html/frontoffice/storage/logs \
    && touch /var/www/html/frontoffice/storage/logs/app.log \
    && chown -R www-data:www-data /var/www/html/frontoffice/storage \
    && chmod 2775 /var/www/html/frontoffice/storage/logs \
    && chmod 664 /var/www/html/frontoffice/storage/logs/app.log
# Pubblicazione frontoffice a build time (prima la faceva docker-setup.sh a ogni avvio, come
# root): DocumentRoot /var/www/html/public = asset comuni + frontoffice/public, mai debug/.
RUN cp -R /var/www/html/frontoffice/public/. /var/www/html/public/ \
    && rm -rf /var/www/html/public/debug \
    && chown -R www-app:www-data /var/www/html/public
USER www-data
