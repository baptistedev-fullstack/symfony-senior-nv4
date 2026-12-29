#!/usr/bin/env bash
# Usage : bash tests/verifier-envoi.sh
# Essaie envoyer-image.sh avec un registre local jetable, sur 127.0.0.1. Rien ne sort de la machine.
# Deux minutes sur un Mac : Docker Desktop attend 30 s un registre arrêté, là où Linux refuse aussitôt.
cd "$(dirname "$0")/.."
set -euo pipefail

echec() { echo "ÉCHEC : $1" >&2; exit 1; }
verifier() { # description, attendu, obtenu
    [ "$2" = "$3" ] || echec "$1 : « $3 » et non « $2 »"
    echo "OK : $1"
}
contient() { # description, motif, texte
    [[ "$3" == *"$2"* ]] || echec "$1 : « $2 » est absent de : $3"
    echo "OK : $1"
}

# registry:3.1.5
registre='registry@sha256:b16f50434f3fc0f545c4b340b166b0d80f229c027859729bff1407396d006586'
nom="senior-nv4-envoi-$$-$RANDOM"
dossier="$(mktemp -d)"
image=''

nettoyer() {
    local code=$? reste
    trap - EXIT
    trap '' INT TERM HUP
    set +e
    [ "$code" -eq 0 ] || tail -n 15 "$dossier/sortie" >&2
    docker rm -f -v "$nom" > /dev/null 2>&1
    [ -z "$image" ] || docker image rm "$image" > /dev/null 2>&1
    # Une liste vide ne prouve rien si Docker ne répond plus : chaque commande doit aussi réussir.
    reste="$(docker ps -aq --filter "name=$nom" && docker image ls -q --filter "label=essai=$nom")" || reste='liste impossible à lire'
    if [ -n "$reste" ]; then
        echo "ÉCHEC : le nettoyage de $nom n'est pas sûr, il reste : $reste" >&2
        [ "$code" -ne 0 ] || code=1
    fi
    rm -rf "$dossier"
    exit "$code"
}
trap nettoyer EXIT
trap 'exit 130' INT TERM HUP

# À la place de l'attente : la noter et, si le cas le demande, remettre le registre en marche.
mkdir "$dossier/bin"
cat > "$dossier/bin/sleep" <<'FAUX'
#!/usr/bin/env bash
echo "$1" >> "$ATTENTES"
[ -n "$REPARER" ] || exit 0
docker start "$REPARER" > /dev/null
curl --silent --output /dev/null --retry 20 --retry-delay 1 --retry-all-errors "http://localhost:$PORT/v2/"
FAUX
chmod +x "$dossier/bin/sleep"

envoyer() { # registre à remettre en marche, ou rien. Pose $code et $attentes.
    : > "$dossier/attentes"
    code=0
    PATH="$dossier/bin:$PATH" ATTENTES="$dossier/attentes" PORT="$port" REPARER="$1" bash tests/envoyer-image.sh "$image" > "$dossier/sortie" 2>&1 || code=$?
    attentes="$(paste -s -d ' ' - < "$dossier/attentes")"
}

# Docker choisit un port libre ; le registre est recréé dessus, arrêté, car un redémarrage changerait un port choisi au hasard.
docker run --quiet -d --name "$nom" -p 127.0.0.1::5000 "$registre" > /dev/null
port="$(docker port "$nom" 5000/tcp | sed 's/.*://')"
docker rm -f -v "$nom" > /dev/null
docker create --name "$nom" -p "127.0.0.1:$port:5000" "$registre" > /dev/null

# L'image du registre, déjà téléchargée et petite, avec une étiquette qui la rend unique.
image="localhost:$port/essai:sha-abc1234"
printf 'FROM %s\nLABEL essai=%s\n' "$registre" "$nom" | docker build --quiet --provenance=false --tag "$image" - > /dev/null

envoyer ''
verifier 'registre en panne : code et attentes' '1, 15 15' "$code, $attentes"
contient 'registre en panne : message' 'trois essais' "$(cat "$dossier/sortie")"

envoyer "$nom"
verifier 'registre réparé après un échec : code et attentes' '0, 15' "$code, $attentes"
contient 'registre réparé : message' 'essai 2 sur 3' "$(cat "$dossier/sortie")"

envoyer ''
verifier 'registre en marche : code et attentes' '0, ' "$code, $attentes"

# L'image locale de l'essai est supprimée : ce qui revient vient donc du registre.
envoyee="$(docker image inspect --format '{{.Id}}' "$image")"
docker image rm "$image" > /dev/null
docker pull --quiet "$image" > /dev/null
verifier 'image relue dans le registre' "$envoyee" "$(docker image inspect --format '{{.Id}}' "$image")"
echo "Envoi vérifié en $SECONDS s."
