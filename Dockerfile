# Un seul fichier pour les quatre services, la banque simulée et les essais d'ensemble.
# « --target dev » : développement et CI. Sans cible, la dernière est construite, l'image de production d'une application :
#   docker build --build-arg APP_DIR=services/orders -t senior-nv4-orders-prod .
#
# Base épinglée par empreinte, car une étiquette peut être repoussée.
# Étiquette correspondante : dunglas/frankenphp:1.14.3-php8.5-trixie (PHP 8.5.14).
# Elle contient déjà pdo_sqlite, dont la banque se sert.
FROM dunglas/frankenphp@sha256:844173728f930a0d5ce86a2b75255b32966b57842f2a302c63fa2c13db687ffb AS base

# pcntl : un worker finit son message avant de s'arrêter.
RUN install-php-extensions amqp intl opcache pcntl pdo_pgsql

COPY docker/php.ini $PHP_INI_DIR/conf.d/zz-app.ini
# Les services sans page ne lancent pas le serveur web.
COPY docker/Caddyfile /etc/frankenphp/Caddyfile

WORKDIR /app

# Le code n'est pas copié : Compose le monte en volume.
FROM base AS dev

RUN install-php-extensions @composer pcov zip

# Construction de la production. Composer reste ici : seul /app passe à la cible finale.
FROM base AS build

# Avant APP_DIR : la même couche sert aux cinq images.
RUN install-php-extensions @composer zip

# services/<nom>, ou tools/fake-bank.
ARG APP_DIR
RUN test -n "$APP_DIR" || { echo 'Donnez --build-arg APP_DIR=services/<nom> ou tools/fake-bank.' >&2; exit 1; }

# Les dépendances d'abord : cette couche ne change que si composer.lock change.
COPY ${APP_DIR}/composer.json ${APP_DIR}/composer.lock ${APP_DIR}/symfony.lock ./
RUN composer install --no-dev --no-interaction --prefer-dist --no-scripts --no-autoloader

# Seulement ce que l'application exécute, nommé un à un : ni tests, ni outils, ni fichiers .env du dépôt, ni contrats.
# Tous les services n'ont pas de pages : un dossier absent est passé.
RUN --mount=type=bind,source=${APP_DIR},target=/source \
    mkdir bin && cp /source/bin/console bin/ \
    && for dossier in config public src templates translations; do \
        if [ -d "/source/$dossier" ]; then cp -R "/source/$dossier" .; fi; \
    done
COPY docker/entrypoint.sh docker/verifier-environnement.php docker/

ENV APP_ENV=prod APP_DEBUG=0 APP_SHARE_DIR=var/share

# Symfony veut un fichier .env : il est vide, et chaque valeur vient de l'environnement du conteneur.
# Le cache est préparé avec des valeurs reconnaissables : tests/verifier-images.sh prouve qu'aucune n'y reste.
RUN printf '%s' "${APP_DIR##*/}" > docker/application \
    && touch .env \
    && composer dump-autoload --no-dev --classmap-authoritative --no-interaction \
    && case "$APP_DIR" in \
        tools/fake-bank) base='sqlite:////tmp/construction-nv4.db' ;; \
        *) base='postgresql://construction-nv4@construction-nv4.invalid/construction-nv4?serverVersion=16&charset=utf8' ;; \
    esac \
    && APP_SECRET=construction-nv4 DATABASE_URL="$base" \
       MESSENGER_AMQP_DSN=amqp://construction-nv4@construction-nv4.invalid/%2f \
       DEFAULT_URI=http://construction-nv4.invalid \
       MAILER_DSN=smtp://construction-nv4.invalid \
       BANK_PUBLIC_URL=http://construction-nv4.invalid BANK_INTERNAL_URL=http://construction-nv4.invalid \
       php bin/console cache:warmup \
    && chmod -R go-w /app

FROM base AS production

# En-têtes du noyau, venus de l'image de base : Debian en a corrigé les failles après sa construction. À retirer quand une
# base plus récente les contient. Avant APP_DIR : la même couche sert aux cinq images.
RUN apt-get update \
    && apt-get install --yes --no-install-recommends --only-upgrade linux-libc-dev \
    && rm -rf /var/lib/apt/lists/*

ARG APP_DIR

# Le droit d'écouter sous le port 1024 est inutile ici, et un binaire qui le porte refuse de démarrer sans capacité.
RUN setcap -r /usr/local/bin/frankenphp \
    && useradd --uid 10001 --no-create-home --home-dir /nonexistent --shell /usr/sbin/nologin app \
    && chown -R 10001:10001 /data /config \
    && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

# Le mode worker garde l'application en mémoire d'une requête à l'autre. Sans effet sur les processus sans page.
# Les traces restent coupées : compose.prod.yaml n'a ni Tempo ni Grafana.
ENV APP_ENV=prod \
    APP_DEBUG=0 \
    APP_SHARE_DIR=var/share \
    FRANKENPHP_CONFIG="worker ./public/index.php" \
    OTEL_SDK_DISABLED=true \
    OTEL_EXPORTER_OTLP_ENDPOINT=http://tempo:4318 \
    OTEL_SERVICE_NAME="${APP_DIR##*/}"

COPY docker/php-prod.ini $PHP_INI_DIR/conf.d/zz-php-prod.ini
COPY --from=build /app /app

USER 10001

EXPOSE 8080

# Pour les sites. PHP répond, sans toucher la base : une panne de la base ne doit pas faire redémarrer un site sain.
# Les workers n'ouvrent pas ce port : compose.prod.yaml leur donne leur propre contrôle.
HEALTHCHECK --interval=10s --timeout=5s --start-period=20s --start-interval=1s --retries=3 \
    CMD ["curl", "--fail", "--silent", "--max-time", "4", "--output", "/dev/null", "http://127.0.0.1:8080/sante/vivant"]

ENTRYPOINT ["/app/docker/entrypoint.sh"]
# Repris de l'image FrankenPHP : ENTRYPOINT l'efface.
CMD ["--config", "/etc/frankenphp/Caddyfile", "--adapter", "caddyfile"]
