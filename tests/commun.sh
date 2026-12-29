# Lu par les scripts de ce dossier : une pile neuve, à part de celle du développement, supprimée à la fin.
# Usage : source tests/commun.sh <nom> <premier port>
# Avec GARDER=1, un échec laisse la pile en marche, pour la regarder.
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/.."

export COMPOSE_PROJECT_NAME="senior-nv4-$1"
export ORDERS_PORT="$2" BANK_PORT="$(($2 + 1))" MAILPIT_PORT="$(($2 + 2))" GRAFANA_PORT="$(($2 + 3))"
# Le client a dix secondes pour payer, et non quinze minutes.
export PAYMENT_DELAY=PT10S OTEL_SDK_DISABLED=true
# Une adresse donnée par l'environnement enverrait les formulaires ailleurs.
unset SHOP_PUBLIC_URL BANK_PUBLIC_URL PAYMENT_WEBHOOK_URL
# Tout ce que le script écrit à part. Il y a là des emails d'essai : effacé à la fin, échec ou non.
temporaire="$(mktemp -d)"
quiet="$temporaire/docker"

# Le texte de Docker n'est montré que si la commande échoue. Son code est gardé : celui du bilan dit « faux » (1) ou
# « aucun bilan possible » (2).
compose() {
    local code=0
    docker compose "$@" 2>"$quiet" || code=$?
    [ "$code" -eq 0 ] || cat "$quiet" >&2
    return "$code"
}
essais() { compose run --rm --no-deps -T system-tests "$@"; }
parcours() { essais bin/parcours "$@"; }
bilan() { essais bin/bilan "$@"; }
sql() { compose exec -T postgres psql -U postgres -d "$1" -v ON_ERROR_STOP=1 -tAc "$2"; }

etape() { printf '\n== %s (%s s)\n' "$1" "$SECONDS"; }
echec() { echo "ÉCHEC : $1" >&2; exit 1; }

# Attend qu'une commande réussisse : attendre <secondes> <quoi> <commande…>
attendre() {
    local fin=$((SECONDS + $1)) quoi="$2"
    shift 2
    until "$@"; do
        [ "$SECONDS" -lt "$fin" ] || echec "toujours pas : $quoi."
        sleep 0.3
    done
}

# Cherche chaque ligne du premier fichier dans le second. Code 0 : aucune n'y est. 1 : une fuite, dont cinq lignes sont
# montrées. 2 : rien n'a pu être contrôlé, ce qui n'est pas un succès.
# Un fichier entre les deux, et non un tube : « head » ou « grep -q » s'arrêtent avant la fin, la commande d'avant meurt,
# et « pipefail » fait passer une grosse fuite pour une recherche vide.
sans_fuite() {
    local code=0 fichier
    for fichier in "$1" "$2"; do
        [ -r "$fichier" ] && [ -s "$fichier" ] || { echo "Vide ou illisible : $fichier" >&2; return 2; }
    done
    LC_ALL=C grep -aF -f "$1" -- "$2" >"$temporaire/fuites" || code=$?
    case "$code" in
        0) sed -n '1,5p' "$temporaire/fuites" | LC_ALL=C cut -c1-300 >&2; return 1 ;;
        1) return 0 ;;
        *) return 2 ;;
    esac
}

menage() {
    local code=$?
    if [ "$code" -ne 0 ] && [ -n "${GARDER:-}" ]; then
        # Il ne reste que les secrets de la pile, sans lesquels Compose ne la lirait plus.
        find "$temporaire" -type f ! -name secrets.env -delete
        echo "La pile reste en marche : docker compose -p $COMPOSE_PROJECT_NAME logs" >&2
        [ -z "${COMPOSE_ENV_FILES:-}" ] || echo "avec COMPOSE_FILE=$COMPOSE_FILE COMPOSE_ENV_FILES=$COMPOSE_ENV_FILES" >&2
        exit "$code"
    fi
    # Le proxy d'essai de verifier-images.sh n'est pas de Compose, et retiendrait le réseau de la pile.
    docker rm -f "$COMPOSE_PROJECT_NAME-proxy" >/dev/null 2>&1 || true
    # Seulement cette pile et ses volumes : le nom du projet est propre au script.
    local texte
    if ! texte="$(docker compose --profile '*' down --volumes --remove-orphans 2>&1)"; then
        printf '%s\nÉCHEC du ménage : il reste des conteneurs ou des volumes de %s.\n' "$texte" "$COMPOSE_PROJECT_NAME" >&2
        [ "$code" -ne 0 ] || code=1
    fi
    # Après « down », qui lit les secrets.
    rm -rf "$temporaire"
    exit "$code"
}
trap menage EXIT
trap 'exit 130' INT TERM

compose --profile '*' down --volumes --remove-orphans

# La pile de production, avec les images de tests/construire-images.sh et des secrets neufs, hors du dépôt. Telle quelle,
# sans compte « essais » ; « avec_essais » ajoute ensuite ce qu'il faut au bilan et à « parcours ».
pile_de_production() {
    bash infra/creer-secrets.sh "$temporaire/secrets.env" >/dev/null
    local nom
    # Une variable de la machine passerait devant le fichier.
    while IFS='=' read -r nom _; do unset "$nom"; done <"$temporaire/secrets.env"
    unset IMAGE_PREFIX IMAGE_TAG SYMFONY_TRUSTED_PROXIES
    export COMPOSE_FILE=compose.prod.yaml COMPOSE_ENV_FILES="$temporaire/secrets.env"
    export IMAGE_PREFIX="${PREFIXE_DES_IMAGES:-senior-nv4-}" IMAGE_SUFFIX=-prod
    ESSAIS_AMQP_PASSWORD="$(openssl rand -hex 24)"
    ESSAIS_DB_PASSWORD="$(openssl rand -hex 24)"
    export ESSAIS_AMQP_PASSWORD ESSAIS_DB_PASSWORD
}

# Le compte « essais » n'est créé qu'avec des volumes vides : à appeler avant le « up » d'une pile neuve.
avec_essais() { export COMPOSE_FILE=compose.prod.yaml:tests/compose.essais.yaml; }
