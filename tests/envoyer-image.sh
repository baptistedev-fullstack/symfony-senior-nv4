#!/usr/bin/env bash
# Usage : bash tests/envoyer-image.sh <image:étiquette>
# Trois essais, 15 s d'écart : une panne passagère du registre ne doit pas obliger à tout reconstruire.
# Essayé par tests/verifier-envoi.sh.
set -euo pipefail

image="${1:?Usage : bash tests/envoyer-image.sh <image:étiquette>}"

for essai in 1 2 3; do
    if docker push "$image"; then
        echo "OK : $image envoyée, essai $essai sur 3"
        exit 0
    fi
    [ "$essai" -eq 3 ] || { echo "Essai $essai sur 3 échoué, nouvel essai dans 15 s." >&2; sleep 15; }
done
echo "ÉCHEC : $image n'a pas pu être envoyée en trois essais." >&2
exit 1
