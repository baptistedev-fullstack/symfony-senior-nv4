#!/bin/sh
# Contrôle l'environnement, puis lance le serveur ou la commande donnée.
set -eu

cd /app

php docker/verifier-environnement.php

exec docker-php-entrypoint "$@"
