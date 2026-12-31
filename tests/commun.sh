# Lu par les scripts de ce dossier : une pile neuve, à part de celle du développement, supprimée à la fin.
# Usage : source tests/commun.sh <nom> <premier port>
# Un échec garde les journaux des conteneurs dans $JOURNAUX, ou dans senior-nv4-journaux du dossier temporaire.
# Avec GARDER=1, il laisse aussi la pile en marche, pour la regarder.
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/.."

# Aucune variable du terminal ne change ce qui est essayé : toutes celles que lisent les fichiers Compose sont oubliées.
for nom in COMPOSE_FILE COMPOSE_PROFILES COMPOSE_ENV_FILES \
    $(sed -nE 's/^ +([A-Z][A-Z_]+):$/\1/p' compose.yaml compose.prod.yaml tests/compose.essais.yaml) \
    $(grep -ohE '\$\{[A-Z_]+' compose.yaml compose.prod.yaml tests/compose.essais.yaml | tr -d '${'); do
    unset "$nom"
done

export COMPOSE_PROJECT_NAME="senior-nv4-$1"
export ORDERS_PORT="$2" BANK_PORT="$(($2 + 1))" MAILPIT_PORT="$(($2 + 2))" GRAFANA_PORT="$(($2 + 3))"
# Le client a dix secondes pour payer, et non quinze minutes.
export PAYMENT_DELAY=PT10S OTEL_SDK_DISABLED=true
# Tout ce que le script écrit à part. Il y a là des emails d'essai : effacé à la fin, échec ou non.
temporaire="$(mktemp -d)"
quiet="$temporaire/docker"
journaux="${JOURNAUX:-${TMPDIR:-/tmp}/senior-nv4-journaux}/$1"

# Le texte de Docker n'est montré que si la commande échoue. Son code est gardé : celui du bilan dit « faux » (1) ou
# « aucun bilan possible » (2).
compose() {
    local code=0
    docker compose "$@" 2>"$quiet" || code=$?
    [ "$code" -eq 0 ] || cat "$quiet" >&2
    return "$code"
}
# Ce que « ./service » donne aussi : la racine du dépôt, pour DocsConsistencyTest.
REPOSITORY_ROOT="$(git -c core.quotePath=false ls-files --cached --others --exclude-standard 2>/dev/null | cut -d/ -f1 | sort -u || true)"
export REPOSITORY_ROOT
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

# commander [REF=quantité…] : une tasse par défaut. Écrit la référence.
commander() { parcours commander "camille.$RANDOM$RANDOM@exemple.fr" "${@:-TASSE=1}"; }
journal() { compose logs --no-color --no-log-prefix "$1" | { LC_ALL=C grep -aF "$2" || true; }; }
prets() { compose exec -T rabbitmq rabbitmqctl -q list_queues name messages_ready | awk -v file="$1" '$1 == file { print $2 }'; }
en_marche() { [ -n "$(compose ps -q --status running "$1")" ]; }

# couper <stop|kill> <service…> : une coupure qui n'a pas eu lieu ne prouverait rien.
couper() {
    local geste="$1" service
    shift
    for service in "$@"; do en_marche "$service" || echec "$service ne tournait pas : rien à couper."; done
    compose "$geste" "$@"
    for service in "$@"; do ! en_marche "$service" || echec "$service tourne encore après « $geste »."; done
}

# Un verrou sur la ligne ou la table retient le handler après sa réception, au milieu de sa transaction.
retenir() {
    compose exec -T postgres psql -U postgres -d "$1" -qc "SET application_name = 'verrou'; BEGIN; $2; SELECT pg_sleep(60)" >/dev/null 2>&1 &
    attendre 10 "le verrou sur $1" verrou_pris "$1"
}
verrou_pris() { [ "$(sql postgres "SELECT COUNT(*) FROM pg_stat_activity WHERE datname = '$1' AND application_name = 'verrou' AND wait_event = 'PgSleep'")" = 1 ]; }
retenu() { [ "$(sql postgres "SELECT COUNT(*) > 0 FROM pg_stat_activity WHERE datname = '$1' AND usename = '$1' AND wait_event_type = 'Lock'")" = t ]; }

# bilan_juste <commandes> : le code, puis le texte. Un bilan qui n'a pas vu toutes les commandes ne prouve rien.
bilan_juste() {
    local texte code=0 service
    texte="$(bilan --final)" || code=$?
    echo "$texte"
    [ "$code" = 0 ] || echec "le bilan rend le code $code."
    grep -qxF 'Bilan juste : tout est terminé.' <<<"$texte" || echec 'le bilan ne dit pas que tout est juste.'
    grep -qE "^$1 commandes contrôlées : " <<<"$texte" || echec "le bilan n'a pas contrôlé $1 commandes."
    for service in orders stock payment notification; do
        [ "$(sql "$service" "SELECT COUNT(*) FROM messenger_messages WHERE queue_name = 'failed'")" = 0 ] || echec "un message de $service est dans « failed »."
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

# Recopie l'entrée sans les emails, les références ni les secrets tirés pour la pile. Un essai peut échouer justement parce
# qu'un journal en contient, et la CI publie ce qui est gardé. Les valeurs de développement, publiques, restent.
masquer() {
    { cat "$temporaire/secrets.env" 2>/dev/null || true; printf 'A=%s\nB=%s\n' "${ESSAIS_AMQP_PASSWORD:-}" "${ESSAIS_DB_PASSWORD:-}"; } |
        sed -n 's/^[A-Z_]*=//; /./{ s/[][\.*^$|]/\\&/g; s/.*/s|&|(secret)|g/p; }' >"$temporaire/masques" || return 1
    # L'arobase peut être encodée. PostgreSQL recopie des lignes entières, parfois coupées, après « DETAIL ».
    LC_ALL=C sed -f "$temporaire/masques" | LC_ALL=C sed -E \
        -e 's/[^]["<>(),;:=&\\[:space:]]+(@|%(25)*40|\\u0040)([A-Za-z0-9_-]+(\.[A-Za-z0-9_-]+)+|\[[^]]*\])/(email)/g' \
        -e 's/camille\.[0-9a-f]+/(email)/g' -e 's/[Cc]-[0-9A-Za-z]{16}/(référence)/g' -e 's/DETAIL:.*/DETAIL: (masqué)/'
}

# Ce qu'il faut pour comprendre un échec, avant que la pile disparaisse. Rien n'y est écrit sans passer par « masquer ».
garder_les_journaux() {
    local nom dossier
    mkdir -p "$journaux" || return 1
    docker compose --profile '*' logs --no-color --timestamps 2>&1 | masquer >"$journaux/conteneurs.log" || return 1
    for nom in banque coupures faites joueur k6 sans-traces; do
        [ ! -f "$temporaire/$nom" ] || masquer <"$temporaire/$nom" >"$journaux/$nom" || return 1
    done
    # En développement, les applications écrivent dans leur dossier. En production, ces fichiers seraient ceux d'une autre pile.
    if [ -z "${COMPOSE_FILE:-}" ]; then
        for dossier in services/{orders,stock,payment,notification} tools/fake-bank; do
            [ ! -f "$dossier/var/log/dev.log" ] || masquer <"$dossier/var/log/dev.log" >"$journaux/dev-${dossier##*/}.log" || return 1
        done
    fi
    echo "Journaux gardés dans $journaux" >&2
}

# menage [code] : le code de sortie du script, donné par un script qui a son propre « trap ».
menage() {
    local code="${1:-$?}"
    # « || » : un disque plein ne doit pas empêcher le ménage.
    [ "$code" -eq 0 ] || garder_les_journaux || echo "Journaux non gardés dans $journaux." >&2
    # Le proxy d'essai de verifier-images.sh n'est pas de Compose : gardé, il gênerait le lancement suivant.
    docker rm -f "$COMPOSE_PROJECT_NAME-proxy" >/dev/null 2>&1 || true
    if [ "$code" -ne 0 ] && [ -n "${GARDER:-}" ]; then
        # Il ne reste que les secrets de la pile, sans lesquels Compose ne la lirait plus.
        find "$temporaire" -type f ! -name secrets.env -delete
        echo "La pile reste en marche : docker compose -p $COMPOSE_PROJECT_NAME logs" >&2
        [ -z "${COMPOSE_ENV_FILES:-}" ] || echo "avec COMPOSE_FILE=$COMPOSE_FILE COMPOSE_ENV_FILES=$COMPOSE_ENV_FILES" >&2
        exit "$code"
    fi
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
    export COMPOSE_FILE=compose.prod.yaml COMPOSE_ENV_FILES="$temporaire/secrets.env"
    export IMAGE_PREFIX="${PREFIXE_DES_IMAGES:-senior-nv4-}" IMAGE_SUFFIX=-prod
    ESSAIS_AMQP_PASSWORD="$(openssl rand -hex 24)"
    ESSAIS_DB_PASSWORD="$(openssl rand -hex 24)"
    export ESSAIS_AMQP_PASSWORD ESSAIS_DB_PASSWORD
}

# Le compte « essais » n'est créé qu'avec des volumes vides : à appeler avant le « up » d'une pile neuve.
avec_essais() { export COMPOSE_FILE=compose.prod.yaml:tests/compose.essais.yaml; }
