#!/usr/bin/env bash
# Construit les cinq images de production, et l'image de développement d'où partent le bilan et les parcours.
# IMAGE_PREFIX (senior-nv4-) et IMAGE_TAG (latest) changent leurs noms : <préfixe><nom>-prod:<étiquette>.
set -euo pipefail
cd "$(dirname "$0")/.."

for application in orders:services/orders stock:services/stock payment:services/payment notification:services/notification bank:tools/fake-bank; do
    image="${IMAGE_PREFIX:-senior-nv4-}${application%%:*}-prod:${IMAGE_TAG:-latest}"
    echo "== $image (${SECONDS} s)"
    docker build --build-arg APP_DIR="${application#*:}" --tag "$image" .
done
docker build --target dev --tag senior-nv4-dev .
echo "Images construites en ${SECONDS} s."
