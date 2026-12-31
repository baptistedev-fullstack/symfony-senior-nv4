#!/usr/bin/env bash
# Écrit sur une ligne l'identifiant des cinq images de production et de l'image de développement. La CI compare ainsi ce
# qu'elle a construit à ce qu'elle essaie, puis à ce qu'elle envoie.
set -euo pipefail
ligne=''
for nom in orders stock payment notification bank dev; do
    image="${IMAGE_PREFIX:-senior-nv4-}$nom-prod:${IMAGE_TAG:-latest}"
    [ "$nom" != dev ] || image=senior-nv4-dev:latest
    id="$(docker image inspect --format '{{.Id}}' "$image")"
    ligne="$ligne $nom=$id"
done
echo "${ligne# }"
