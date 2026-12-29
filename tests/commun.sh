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
quiet="$(mktemp)"

# Le texte de Docker n'est montré que si la commande échoue.
compose() {
    docker compose "$@" 2>"$quiet" || { cat "$quiet" >&2; return 1; }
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

menage() {
    local code=$?
    if [ "$code" -ne 0 ] && [ -n "${GARDER:-}" ]; then
        echo "La pile reste en marche : docker compose -p $COMPOSE_PROJECT_NAME logs" >&2
        exit "$code"
    fi
    # Seulement cette pile et ses volumes : le nom du projet est propre au script.
    docker compose --profile '*' down --volumes --remove-orphans >/dev/null 2>&1 || true
    rm -f "$quiet"
    exit "$code"
}
trap menage EXIT
trap 'exit 130' INT TERM

compose --profile '*' down --volumes --remove-orphans
