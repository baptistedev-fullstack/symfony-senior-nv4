# Image de développement et de CI, commune aux quatre services, à la banque simulée et aux essais d'ensemble.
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
