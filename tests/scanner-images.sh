#!/usr/bin/env bash
# Usage : bash tests/scanner-images.sh [image…]   sans argument, les cinq images de tests/construire-images.sh.
# Échoue si une image a une faille haute ou critique qui a un correctif, ou si rien n'a pu être examiné.
# Rien n'est envoyé : Trivy télécharge sa base de failles, puis lit une archive de l'image, sur cette machine.
set -euo pipefail
cd "$(dirname "$0")/.."

# aquasec/trivy:0.77.0
trivy='aquasec/trivy@sha256:6c905f47039ccead7e05e9c452b9a880e02d5a410d7eb6b70fa71fd9f7f54a36'
images=("$@")
if [ "$#" -eq 0 ]; then
    for nom in orders stock payment notification bank; do
        images+=("${IMAGE_PREFIX:-senior-nv4-}$nom-prod:${IMAGE_TAG:-latest}")
    done
fi

echec() { echo "ÉCHEC : $1" >&2; [ $# -lt 2 ] || echo "$2" >&2; exit 1; }

dossier="$(mktemp -d)"
trap 'rm -rf "$dossier"' EXIT
trap 'exit 130' INT TERM HUP

# Trivy lit une archive : lui donner docker.sock lui donnerait toute la machine.
# Sous l'utilisateur courant, sinon ses fichiers appartiendraient à root et resteraient sur le disque.
trivy() {
    docker run --rm --user "$(id -u):$(id -g)" --volume "$dossier:/scan" "$trivy" --cache-dir /scan/cache "$@"
}

cp .trivyignore.yaml "$dossier/"
for essai in 1 2 3; do
    ! trivy image --download-db-only --no-progress || break
    [ "$essai" -lt 3 ] || echec 'la base de failles n’a pas pu être téléchargée en trois essais'
    sleep 15
done

fautives=()
for image in "${images[@]}"; do
    echo "== $image"
    docker image inspect "$image" > /dev/null 2>&1 || echec "l'image « $image » n'existe pas"
    rm -f "$dossier/image.tar" "$dossier/rapport.json"
    docker save --output "$dossier/image.tar" "$image" || echec "l'image « $image » n'a pas pu être exportée"
    [ -s "$dossier/image.tar" ] || echec "l'archive de « $image » est vide"

    code=0
    trivy image --input /scan/image.tar --skip-db-update --no-progress --scanners vuln --severity HIGH,CRITICAL --ignore-unfixed \
        --ignorefile /scan/.trivyignore.yaml --list-all-pkgs --format json --output /scan/rapport.json --exit-code 1 || code=$?
    [ -s "$dossier/rapport.json" ] || echec "le scan de « $image » n’a pas abouti"

    # Trivy réussit aussi quand il ne reconnaît rien dans l'image.
    examine="$(trivy convert --quiet --format template \
        --template '{{range .}}{{.Class}} : {{len .Packages}} paquets, {{len .Vulnerabilities}} failles, {{.Target}}{{"\n"}}{{end}}' /scan/rapport.json)"
    grep -qE '^os-pkgs : [1-9]' <<< "$examine" || echec "aucun paquet du système trouvé dans « $image » : rien n’a été examiné" "$examine"
    # Les paquets de Composer à part : le binaire de FrankenPHP donne à lui seul des « lang-pkgs ».
    grep -qE '^lang-pkgs : [1-9][0-9]* paquets, .*vendor/composer/installed\.json$' <<< "$examine" \
        || echec "aucun paquet de Composer trouvé dans « $image » : l’application n’a pas été examinée" "$examine"
    echo "$examine"

    if [ "$code" -ne 0 ]; then
        trivy convert --quiet --format table --table-mode detailed /scan/rapport.json
        fautives+=("$image")
    fi
done

[ "${#fautives[@]}" -eq 0 ] || echec "des failles hautes ou critiques ont un correctif dans : ${fautives[*]}"
echo "OK : aucune faille haute ou critique corrigeable dans ${#images[@]} images, en $SECONDS s."
