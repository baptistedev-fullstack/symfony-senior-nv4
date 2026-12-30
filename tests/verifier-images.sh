#!/usr/bin/env bash
# Essaie les vraies images de production, lancées par compose.prod.yaml : leur contenu, les refus de démarrer, les pages,
# le mode worker, les journaux, un arrêt en plein travail, puis le bilan. Après tests/construire-images.sh.
# Le premier écart arrête le script. TOUT_VOIR=1 les montre tous. Quelques minutes.
source "$(dirname "${BASH_SOURCE[0]}")/commun.sh" images 8584

applications='orders stock payment notification bank'
ecarts=0
rate() {
    [ -n "${TOUT_VOIR:-}" ] || echec "$1"
    echo "ÉCHEC : $1" >&2
    ecarts=$((ecarts + 1))
}
verifier() { # description, attendu, obtenu
    if [ "$2" = "$3" ]; then echo "OK : $1"; else rate "$1 : « ${3:0:600} » et non « $2 »"; fi
}
contient() { # description, motif, texte
    if [[ "$3" == *"$2"* ]]; then echo "OK : $1"; else rate "$1 : « $2 » est absent de : ${3:0:600}"; fi
}
sans() { # description, motif, texte
    if [[ "$3" != *"$2"* ]]; then echo "OK : $1"; else rate "$1 : « $2 » est présent"; fi
}

pile_de_production
export PAYMENT_DELAY=PT5M
image() { echo "${IMAGE_PREFIX}$1-prod:latest"; }
for application in $applications; do
    docker image inspect "$(image "$application")" >/dev/null 2>&1 || echec "l'image $(image "$application") n'existe pas : bash tests/construire-images.sh."
done

etape 'Le contenu des images'
for application in $applications; do
    extensions='amqp,intl,pcntl,pdo_pgsql,Zend OPcache'
    [ "$application" != bank ] || extensions="$extensions,pdo_sqlite"
    verifier "$application : utilisateur" 10001 "$(docker run --rm --entrypoint id "$(image "$application")" -u)"
    verifier "$application : extensions, et réglages de PHP" "${extensions//,/ } | expose_php=non display_errors=non ignore_args=oui" \
        "$(docker run --rm --entrypoint php "$(image "$application")" -r '
            echo implode(" ", array_filter(explode(",", $argv[1]), extension_loaded(...))), " |";
            foreach (["expose_php" => "expose_php", "display_errors" => "display_errors", "zend.exception_ignore_args" => "ignore_args"] as $reglage => $nom) {
                echo " $nom=", filter_var(ini_get($reglage), FILTER_VALIDATE_BOOL) ? "oui" : "non";
            }' "$extensions")"
    verifier "$application : rien de superflu, de local, de modifiable ni de factice" 'image examinée' \
        "$(docker run --rm --entrypoint sh "$(image "$application")" -c '
            cd /app
            for chemin in tests docs .git .env.dev .env.test .env.local Dockerfile compose.yaml /contracts infection deptrac.yaml \
                phpunit.dist.xml phpstan.dist.neon bin/phpunit vendor/phpunit vendor/phpstan/phpstan vendor/phpstan/extension-installer vendor/infection vendor/deptrac \
                vendor/friendsofphp vendor/dama vendor/symfony/browser-kit vendor/symfony/phpunit-bridge; do
                [ ! -e "$chemin" ] || echo "présent : $chemin"
            done
            ! command -v composer || echo "présent : composer"
            [ -f .env ] && [ ! -s .env ] || echo "le fichier .env n’est pas vide"
            find / -xdev \( -name ".env.local*" -o -name "*.decrypt.private.php" \) 2>/dev/null | sed "s/^/fichier local : /"
            find . \( -name "* [0-9]" -o -name "* [0-9].*" \) | sed "s/^/copie : /"
            find . ! -type l -perm /022 | sed "s/^/modifiable : /"
            for chemin in src var/cache/prod vendor; do
                ! touch "$chemin/essai" 2> /dev/null || echo "écriture possible : $chemin"
            done
            grep -rl construction-nv4 . | sed "s/^/valeur de construction : /"
            # Les mêmes commandes, là où elles doivent trouver et écrire : sans elles, ce silence ne prouverait rien.
            [ -n "$(grep -rl Kernel var/cache/prod)" ] && touch /tmp/essai && echo "image examinée"
        ')"
    echo "$application : $(($(docker image inspect --format '{{.Size}}' "$(image "$application")") / 1000000)) Mo"
done

etape '.env.local n’est ni suivi par git, ni envoyé à la construction'
for chemin in .env.local services/orders/.env.local tools/fake-bank/.env.prod.local config/secrets/prod/prod.decrypt.private.php; do
    git check-ignore -q "$chemin" || rate "git suivrait $chemin."
done
verifier 'aucun fichier local suivi' '' "$(git ls-files | { grep -E '\.env(\..*)?\.local|decrypt\.private\.php' || true; })"
# Une copie du dépôt, jamais le dépôt lui-même, reçoit de faux fichiers secrets ; « FROM scratch » rend ce qu'elle envoie.
contexte="$temporaire/depot"
mkdir -p "$contexte"
git ls-files -z | xargs -0 tar -cf - | tar -xf - -C "$contexte"
mkdir -p "$contexte/services/orders/config/secrets/prod"
for chemin in .env.local services/orders/.env.local services/orders/config/secrets/prod/prod.decrypt.private.php; do
    echo 'valeur-factice' >"$contexte/$chemin"
done
printf 'FROM scratch\nCOPY . /\n' | docker build --quiet --file - --output "type=local,dest=$temporaire/recu" "$contexte" >/dev/null
[ -f "$temporaire/recu/services/orders/composer.json" ] || rate 'le contexte reçu est vide : rien n’est prouvé.'
verifier 'aucun secret dans le contexte de construction' '' \
    "$(find "$temporaire/recu" -name '.env.local*' -o -name '*.decrypt.private.php')"

etape 'Refus de démarrer : chaque secret, absent, vide, puis avec la valeur du dépôt'
du_depot() { # nom : sa valeur de développement, lue dans le dépôt
    local application=${1%%_*} dossier
    dossier="services/$(echo "$application" | tr '[:upper:]' '[:lower:]')"
    [ "$application" != BANK ] || dossier=tools/fake-bank
    case "$1" in
        *_APP_SECRET) sed -n 's/^APP_SECRET=//p' "$dossier/.env.dev" ;;
        *) sed -n "/.*$1: \"\${$1:-\([^\"]*\)}\".*/{s//\1/p;q;}" compose.yaml ;;
    esac
}
noms="$(cut -d= -f1 "$temporaire/secrets.env")"
verifier 'seize secrets' 16 "$(wc -l <<<"$noms" | tr -d ' ')"
docker compose config -q || echec 'compose.prod.yaml ne se lit pas avec des secrets neufs.'
docker compose run --rm --no-deps -T secrets >/dev/null 2>&1 || rate 'des secrets neufs sont refusés.'
refus() { # description, motif attendu, valeur à ne pas montrer, commande qui doit échouer
    local description="$1" motif="$2" cache="$3" sortie
    shift 3
    if sortie="$("$@" 2>&1)"; then
        rate "$description : accepté."
        return 0
    fi
    [[ "$sortie" == *"$motif"* ]] || { rate "$description : « $motif » est absent de : ${sortie:0:600}"; return 0; }
    [ -z "$cache" ] || [[ "$sortie" != *"$cache"* ]] || { rate "$description : la valeur est montrée."; return 0; }
    echo "OK : $description"
}
for nom in $noms; do
    { grep -v "^$nom=" "$temporaire/secrets.env" || true; } >"$temporaire/incomplet.env"
    refus "$nom absent" "$nom est obligatoire" '' env COMPOSE_ENV_FILES="$temporaire/incomplet.env" docker compose config -q
    refus "$nom vide" "$nom est obligatoire" '' env "$nom=" docker compose config -q
    valeur="$(du_depot "$nom")"
    [ -n "$valeur" ] || echec "pas de valeur du dépôt pour $nom."
    refus "$nom du dépôt" "$nom : vaut une valeur écrite dans le dépôt" "$valeur" env "$nom=$valeur" docker compose run --rm --no-deps -T secrets
done
valeur='$ecretf0rt3st'
refus 'APP_SECRET de .env.test' 'ORDERS_APP_SECRET : vaut une valeur écrite dans le dépôt' "$valeur" \
    env "ORDERS_APP_SECRET=$valeur" docker compose run --rm --no-deps -T secrets
if POSTGRES_PASSWORD=postgres-dev docker compose up -d --wait >/dev/null 2>&1; then
    rate '« up » avec le mot de passe de développement de PostgreSQL : accepté.'
fi
# La cause exacte, dans le journal du contrôle : un « up » raté pour une autre raison ne prouverait rien.
contient '« up » arrêté par le contrôle des secrets' 'POSTGRES_PASSWORD : vaut une valeur écrite dans le dépôt' \
    "$(docker compose logs --no-color secrets 2>&1)"
demarres="$(docker compose ps --status running --services)"
sans 'PostgreSQL n’a pas démarré' postgres "$demarres"
sans 'RabbitMQ n’a pas démarré' rabbitmq "$demarres"
sans 'la boutique n’a pas démarré' orders "$demarres"
compose down --volumes --remove-orphans

etape 'Chaque image refuse aussi seule, sans Compose'
bons=(-e APP_SECRET=0123456789abcdef0123456789abcdef -e 'DATABASE_URL=postgresql://app:unbonmotdepasse@base/app'
    -e 'MESSENGER_AMQP_DSN=amqp://app:unbonmotdepasse@rabbit/%2f' -e BANK_API_TOKEN=unbonjeton
    -e BANK_WEBHOOK_SECRET=whsec_MDEyMzQ1Njc4OTAxMjM0NTY3ODkwMTIz -e DEFAULT_URI=http://boutique.invalid
    -e BANK_PUBLIC_URL=http://banque.invalid -e MAILER_DSN=smtp://mail.invalid -e SHOP_PUBLIC_URL=http://boutique.invalid
    -e BANK_INTERNAL_URL=http://bank:8080 -e PAYMENT_WEBHOOK_URL=http://payment:8080/webhook/bank)
for application in $applications; do
    seule=(docker run --rm "${bons[@]}")
    commande=("$(image "$application")" php -r 'echo "démarré";')
    verifier "$application : de bonnes valeurs" démarré "$("${seule[@]}" "${commande[@]}" 2>&1)"
    refus "$application sans APP_SECRET" 'APP_SECRET : est absente ou vide' '' "${seule[@]}" -e APP_SECRET= "${commande[@]}"
    secret="$(du_depot "$(echo "$application" | tr '[:lower:]' '[:upper:]')_APP_SECRET")"
    refus "$application avec l’APP_SECRET de son .env.dev" 'APP_SECRET : vaut une valeur écrite dans le dépôt' "$secret" \
        "${seule[@]}" -e "APP_SECRET=$secret" "${commande[@]}"
    case "$application" in
        orders | bank)
            refus "$application en https sans proxy déclaré" 'SYMFONY_TRUSTED_PROXIES : est vide' '' \
                "${seule[@]}" -e DEFAULT_URI=https://site.invalid "${commande[@]}"
            refus "$application avec un proxy « /0 »" 'SYMFONY_TRUSTED_PROXIES : contient un sous-réseau « /0 »' '' \
                "${seule[@]}" -e 'SYMFONY_TRUSTED_PROXIES=10.0.0.1, 0.0.0.0/0' "${commande[@]}"
            verifier "$application en https avec son proxy" démarré "$("${seule[@]}" -e DEFAULT_URI=https://site.invalid \
                -e SYMFONY_TRUSTED_PROXIES=10.0.0.1 "${commande[@]}" 2>&1)"
            ;;
    esac
    case "$application" in
        payment)
            refus 'payment sans adresse de la banque' 'BANK_INTERNAL_URL : est absente' '' \
                "${seule[@]}" -e BANK_INTERNAL_URL= "${commande[@]}"
            ;;
        bank)
            refus 'bank sans adresse de la boutique' 'SHOP_PUBLIC_URL : est absente' '' \
                "${seule[@]}" -e SHOP_PUBLIC_URL= "${commande[@]}"
            ;;
    esac
    case "$application" in
        payment | bank)
            refus "$application avec le jeton de développement" 'BANK_API_TOKEN : vaut' bank-api-token-dev \
                "${seule[@]}" -e BANK_API_TOKEN=bank-api-token-dev "${commande[@]}"
            refus "$application sans secret de webhook" 'BANK_WEBHOOK_SECRET : est absente' '' \
                "${seule[@]}" -e BANK_WEBHOOK_SECRET= "${commande[@]}"
            ;;
    esac
    [ "$application" = bank ] || refus "$application avec le mot de passe de développement de sa base" 'DATABASE_URL : vaut' \
        "$application-db-dev" "${seule[@]}" -e "DATABASE_URL=postgresql://$application:$application-db-dev@base/$application" "${commande[@]}"
done

etape 'La pile de production, telle quelle : aucun compte « essais »'
# pile_de_production a exporté ESSAIS_* : compose.prod.yaml doit les ignorer.
[ -n "$ESSAIS_AMQP_PASSWORD$ESSAIS_DB_PASSWORD" ] || echec 'ESSAIS_* devraient être exportés ici.'
debut=$SECONDS
compose up -d --wait
echo "Pile prête en $((SECONDS - debut)) s."
comptes="$(compose exec -T rabbitmq rabbitmqctl -q list_users)"
contient 'RabbitMQ a le compte de Commande' orders "$comptes"
sans 'RabbitMQ n’a ni « essais » ni « guest »' essais "$comptes"
sans 'RabbitMQ n’a pas « guest »' guest "$comptes"
verifier 'PostgreSQL : un rôle par service, aucun « essais »' 'notification orders payment postgres stock' \
    "$(sql postgres "SELECT string_agg(rolname, ' ' ORDER BY rolname) FROM pg_roles WHERE rolname !~ '^pg_'")"
verifier 'PostgreSQL : aucune base de test' 'notification orders payment postgres stock template0 template1' \
    "$(sql postgres "SELECT string_agg(datname, ' ' ORDER BY datname) FROM pg_database")"
tous_les_conteneurs() { # pose $conteneurs. Une liste vide ou courte ferait réussir les contrôles qui suivent.
    conteneurs="$(compose ps -aq)" || echec 'les conteneurs ne se listent pas.'
    [ "$(grep -c . <<<"$conteneurs")" -ge 15 ] || rate "moins de quinze conteneurs : « $conteneurs »"
}
tous_les_conteneurs
environnements="$(docker inspect --format '{{range .Config.Env}}{{println .}}{{end}}' $conteneurs)" \
    || echec 'les conteneurs ne se lisent pas.'
contient 'les environnements se lisent' POSTGRES_PASSWORD= "$environnements"
sans 'aucun conteneur ne reçoit ESSAIS_*' ESSAIS_ "$environnements"

longs='orders orders-relay orders-worker stock-relay stock-worker payment payment-relay payment-worker payment-jobs notification-worker bank bank-worker'
verifier 'quinze conteneurs, tous en bonne santé' 15 "$(compose ps --format '{{.Health}}' | grep -cx healthy)"
for service in orders payment bank; do
    journal="$(compose logs --no-log-prefix "$service")"
    fils="$(sed -n 's/.*"worker_threads":\([0-9]*\).*/\1/p' <<<"$journal")"
    [ "${fils:-0}" -ge 1 ] && echo "OK : $service en mode worker, $fils fils" || rate "$service n'est pas en mode worker."
done
for service in orders stock payment notification bank; do
    contient "$service : migration relancée sans effet" 'Already at the latest version' \
        "$(docker compose run --rm --no-deps -T "$service-migrate" 2>&1)"
done

etape 'Durcissement'
for service in $longs; do
    verifier "$service : écriture dans les seuls dossiers en mémoire ou en volume" '/tmp /data /config /app/var/share /app/var/cache/prod/pools' \
        "$(compose exec -T "$service" sh -c '
            for d in /tmp /data /config /app/var/share /app/var/cache/prod/pools /app /app/public /app/src /app/var /app/var/cache/prod /etc /usr/local/bin; do
                touch "$d/essai" 2> /dev/null && rm "$d/essai" && echo "$d"
            done; true' | paste -s -d ' ' -)"
    verifier "$service : utilisateur, capacités et nouveaux privilèges" \
        'Uid:10001100011000110001 CapPrm:0000000000000000 CapEff:0000000000000000 CapBnd:0000000000000000 NoNewPrivs:1' \
        "$(compose exec -T "$service" grep -E '^(Uid|CapPrm|CapEff|CapBnd|NoNewPrivs):' /proc/1/status | tr -d '\t' | paste -s -d ' ' -)"
    verifier "$service : image en lecture seule" true "$(docker inspect --format '{{.HostConfig.ReadonlyRootfs}}' "$(compose ps -q "$service")")"
done
verifier 'le volume SQLite de la banque est à son utilisateur' '10001 10001' "$(compose exec -T bank stat -c '%u %g' /data/bank.db)"
# Une ligne par service publié. Docker mêle ses ports ouverts et publiés, dans un ordre qui change d'une machine à l'autre.
publies="$(docker ps --filter "label=com.docker.compose.project=$COMPOSE_PROJECT_NAME" \
    --format '{{.Label "com.docker.compose.service"}} {{.Ports}}' | { grep -- '->' || true; })"
verifier 'ports ouverts ailleurs que sur 127.0.0.1' '' "$(tr ',' '\n' <<<"$publies" | { grep -- '->' || true; } | { grep -v '127\.0\.0\.1:' || true; })"
verifier 'services publiés' 'bank mailpit orders' "$(cut -d ' ' -f 1 <<<"$publies" | sort -u | paste -s -d ' ' -)"

boutique="http://127.0.0.1:$ORDERS_PORT"
banque="http://127.0.0.1:$BANK_PORT"
csp="default-src 'none'; style-src 'self'; img-src data:; form-action 'self'; base-uri 'none'; frame-ancestors 'none'"
demander() { # adresse, options de curl. Pose $statut ; la réponse est dans les fichiers « corps » et « entetes ».
    local adresse="$1"
    shift
    statut="$(curl --silent --show-error --max-time 30 --dump-header "$temporaire/entetes" --output "$temporaire/corps" \
        --write-out '%{http_code}' "$@" "$adresse")" || statut="curl a échoué sur $adresse"
}
entete() { # nom : toutes ses valeurs, pour voir un en-tête envoyé deux fois
    tr -d '\r' <"$temporaire/entetes" | awk -v nom="$1" -F': ' 'tolower($1) == tolower(nom) { sub(/^[^:]*: /, ""); print }' | paste -s -d '|' -
}
en_tetes() { # description, CSP attendue
    verifier "$1 : une seule CSP" "$2" "$(entete Content-Security-Policy)"
    verifier "$1 : autres en-têtes, sans version de PHP" 'nosniff DENY same-origin []' \
        "$(entete X-Content-Type-Options) $(entete X-Frame-Options) $(entete Referrer-Policy) [$(entete X-Powered-By)]"
}
muette() { # statut attendu, titre : la page de production, sans rien de technique
    verifier "page $1" "$1" "$statut"
    contient "page $1 : titre" "<h1>$2</h1>" "$(cat "$temporaire/corps")"
    verifier "page $1 : aucun détail technique" '' \
        "$({ grep -ioE 'exception|sqlstate|symfony|doctrine|/app/|vendor|\.php|stack trace|warning' "$temporaire/corps" || true; })"
    en_tetes "page $1" "$csp"
}
identifiant_de_formulaire() { openssl rand -hex 16 | sed -E 's/^(.{8})(.{4}).(.{3}).(.{3})(.{12})$/\1-\2-4\3-a\4-\5/'; }
commander() { # options de curl : un envoi du formulaire, comme par le navigateur
    demander "$boutique/commander" --header "Origin: $boutique" --data-urlencode _token=csrf-token \
        --data-urlencode "form_id=$(identifiant_de_formulaire)" "$@"
}
reference_rendue() { entete Location | sed -n 's#.*/commande/\(C-[0-9A-Z]\{16\}\)$#\1#p'; }
nombre_de_commandes() { sql orders 'SELECT COUNT(*) FROM orders'; }
prives="$temporaire/prives"
: >"$prives"

etape 'Les pages : en-têtes, hôtes et cache'
demander "$boutique/"
verifier 'accueil' 200 "$statut"
en_tetes accueil "$csp"
verifier 'accueil : cache' 'no-cache, private' "$(entete Cache-Control)"
demander "$boutique/style.css"
en_tetes style.css "$csp"
[ -n "$(entete Etag)" ] && echo 'OK : style.css a une empreinte' || rate 'style.css sans ETag.'
demander "$boutique/sante/pret"
verifier 'santé : jamais en cache' 'no-store, private' "$(entete Cache-Control)"
demander "$boutique/inconnue?nom=prive-adresse" --header 'Referer: http://exemple.invalid/commande/C-PRIVEPRIVEPRIVE1'
printf 'prive-adresse\nC-PRIVEPRIVEPRIVE1\n' >>"$prives"
muette 404 'Page introuvable'
commander --data-urlencode 'quantities[TASSE]=1' --data-urlencode 'email=prive-premier@exemple.fr'
verifier 'commande' 303 "$statut"
premiere="$(reference_rendue)"
[ -n "$premiere" ] || echec 'la réponse ne donne pas de référence.'
a_payer() { demander "$boutique/commande/$1" && grep -q '<p class="status to_pay"' "$temporaire/corps"; }
confirmee() { demander "$boutique/commande/$1" && grep -q '<p class="status confirmed"' "$temporaire/corps"; }
attendre 60 "la commande à payer" a_payer "$premiere"
verifier 'page de la commande : jamais en cache' 'no-store, private' "$(entete Cache-Control)"
en_tetes 'page de la commande' "$csp"
lien="$(sed -n "s#.*href=\"\($banque/payer/[^\"]*\)\".*#\1#p" "$temporaire/corps" | sed 's/&amp;/\&/g')"
contient 'elle mène à la banque' "$banque/payer/" "$lien"
demander "$lien"
verifier 'page de la banque' 200 "$statut"
en_tetes 'page de la banque' "default-src 'none'; style-src 'self'; img-src data:; form-action 'self' $boutique; base-uri 'none'; frame-ancestors 'none'"
verifier 'page de la banque : jamais en cache' 'no-store, private' "$(entete Cache-Control)"
demander "$banque/inconnue"
en_tetes '404 de la banque' "$csp"

pirate=(--header 'Host: pirate.example' --header "X-Forwarded-Host: 127.0.0.1:$ORDERS_PORT")
demander "$boutique/commande/$premiere" "${pirate[@]}"
verifier 'boutique : hôte étranger, même déguisé' 400 "$statut"
sans 'il ne lit pas la commande' "$premiere" "$(cat "$temporaire/corps")"
verifier 'chaque fil le refuse' '100 400' \
    "$(curl --silent --max-time 60 --parallel --output /dev/null --write-out '%{http_code}\n' "${pirate[@]}" "$boutique/?[1-100]" | sort | uniq -c | xargs)"
demander "$boutique/" --header 'X-Forwarded-Host: pirate.example'
verifier 'X-Forwarded-Host étranger ignoré' 200 "$statut"
demander "$boutique/" --header "Host: localhost:$ORDERS_PORT"
verifier 'localhost est accepté' 200 "$statut"
demander "$banque/sante/vivant" --header 'Host: pirate.example'
verifier 'banque : hôte étranger' 400 "$statut"
interne() { compose exec -T payment curl --silent --output /dev/null --max-time 10 --write-out '%{http_code}' "$@"; }
verifier 'paiement : hôte étranger' 400 "$(interne --header 'Host: pirate.example' http://127.0.0.1:8080/sante/vivant)"
verifier 'paiement : appelé par son nom' 200 "$(interne --header 'Host: payment:8080' http://127.0.0.1:8080/sante/vivant)"
entetes_paiement="$(compose exec -T payment curl --silent --output /dev/null --dump-header - --header 'Host: payment:8080' http://127.0.0.1:8080/inconnue | tr -d '\r')"
contient 'paiement : page inconnue' '404' "$entetes_paiement"
verifier 'paiement : une seule CSP, sans version de PHP' '1 0' \
    "$(grep -ci '^content-security-policy:' <<<"$entetes_paiement") $(grep -ci '^x-powered-by:' <<<"$entetes_paiement" || true)"

etape 'Envois trop gros : refusés, et aucune commande'
head -c 9000000 /dev/zero | tr '\0' a >"$temporaire/enorme"
# Le même, en champ de formulaire déjà écrit : « --data-urlencode » ne lit pas un fichier de cette taille.
{ printf 'bourrage='; cat "$temporaire/enorme"; } >"$temporaire/champ-enorme"
head -c 20000 /dev/zero | tr '\0' a >"$temporaire/gros"
awk 'BEGIN { for (i = 0; i < 1200; i++) printf "f%d=1&", i }' >"$temporaire/champs"
valide=(--data-urlencode 'quantities[TASSE]=1' --data-urlencode 'email=prive-gros@exemple.fr')
multiple=(--header "Origin: $boutique" --header 'Transfer-Encoding: chunked' --form _token=csrf-token
    --form 'quantities[TASSE]=1' --form 'email=prive-gros@exemple.fr')
avant="$(nombre_de_commandes)"
sans_avertissement() { verifier "$1 : aucun avertissement de PHP" '' "$({ grep -io 'warning\|fatal error' "$temporaire/corps" || true; })"; }
commander "${valide[@]}" --data-binary "@$temporaire/champ-enorme"
verifier 'corps de 9 Mo' 413 "$statut"
sans_avertissement 'corps de 9 Mo'
commander "${valide[@]}" --data-binary "@$temporaire/champs"
verifier '1200 champs' 400 "$statut"
sans_avertissement '1200 champs'
for cas in gros enorme; do
    demander "$boutique/commander" "${multiple[@]}" --form "form_id=$(identifiant_de_formulaire)" --form "bourrage=<$temporaire/$cas"
    verifier "multipart en morceaux ($cas)" 413 "$statut"
    sans_avertissement "multipart en morceaux ($cas)"
done
commander "${valide[@]}" --header 'Transfer-Encoding: chunked' --data-binary "@$temporaire/champ-enorme"
verifier 'formulaire simple en morceaux, 9 Mo' 413 "$statut"
demander "$boutique/" --header "X-Gros: $(head -c 30000 "$temporaire/enorme")"
verifier 'en-têtes démesurés' 431 "$statut"
demander "$banque/api/payments" --header 'Content-Type: application/json' --data-binary "@$temporaire/gros"
verifier 'banque : corps de 20 Ko' 413 "$statut"
verifier 'aucune commande créée' "$avant" "$(nombre_de_commandes)"
# Sans ce témoin, les refus pourraient venir d'un formulaire mal écrit.
demander "$boutique/commander" "${multiple[@]}" --form "form_id=$(identifiant_de_formulaire)"
verifier 'le même multipart, petit, est accepté' "303 $((avant + 1))" "$statut $(nombre_de_commandes)"

etape 'Mode worker : rien ne passe d’une requête à l’autre'
paralleles() { curl --silent --max-time 60 --parallel --parallel-max 50 --output /dev/null --write-out '%{http_code}\n' "$1" | sort | uniq -c | xargs; }
mkdir "$temporaire/pages"
curl --silent --max-time 60 --parallel --parallel-max 50 --output "$temporaire/pages/#1" "$boutique/?[1-100]"
verifier 'cent formulaires, cent identifiants différents' 100 \
    "$(grep -ho 'name="form_id" value="[^"]*"' "$temporaire/pages"/* | sort -u | wc -l | tr -d ' ')"
for i in $(seq 1 40); do
    # Un envoi refusé réaffiche ce qui a été tapé : chacun ne doit voir que le sien.
    curl --silent --max-time 60 --header "Origin: $boutique" --data-urlencode _token=csrf-token \
        --data-urlencode "form_id=$(identifiant_de_formulaire)" --data-urlencode 'quantities[TASSE]=99' \
        --data-urlencode "email=prive-marque-$i@exemple.fr" --output "$temporaire/pages/refus-$i" "$boutique/commander" &
    echo "prive-marque-$i" >>"$prives"
done
wait
melanges=''
for i in $(seq 1 40); do
    vus="$({ grep -o 'prive-marque-[0-9]*' "$temporaire/pages/refus-$i" || true; } | sort -u | paste -s -d ' ' -)"
    [ "$vus" = "prive-marque-$i" ] || melanges="$melanges $i:$vus"
done
verifier 'quarante refus en parallèle, chacun le sien' '' "$melanges"
# Dans un autre dossier : les pages de la première rafale ne doivent pas répondre à sa place.
mkdir "$temporaire/suivantes"
curl --silent --max-time 60 --parallel --parallel-max 50 --output "$temporaire/suivantes/#1" "$boutique/?[1-100]" \
    || rate 'la seconde rafale a échoué.'
verifier 'cent formulaires suivants reçus' 100 \
    "$({ grep -l 'name="form_id"' "$temporaire/suivantes"/* 2>/dev/null || true; } | wc -l | tr -d ' ')"
verifier 'les formulaires suivants sont vides' '' "$(grep -rl 'prive-marque' "$temporaire/suivantes" || true)"

# Douze commandes de montants tous différents, ensemble, puis quatre l'une après l'autre.
envoyer_en_fond() { # numéro, THEIERE, TASSE
    curl --silent --max-time 60 --header "Origin: $boutique" --data-urlencode _token=csrf-token \
        --data-urlencode "form_id=$(identifiant_de_formulaire)" --data-urlencode "quantities[THEIERE]=$2" \
        --data-urlencode "quantities[TASSE]=$3" --data-urlencode "email=prive-serie-$1@exemple.fr" \
        --output /dev/null --dump-header "$temporaire/pages/commande-$1" "$boutique/commander"
}
echo prive-serie >>"$prives"
for i in $(seq 0 11); do envoyer_en_fond "$i" $((i % 4)) $((i / 4 + 1)) & done
wait
for i in $(seq 12 15); do envoyer_en_fond "$i" 0 $((i - 8)); done
references=()
faux=''
for i in $(seq 0 15); do
    reference="$(tr -d '\r' <"$temporaire/pages/commande-$i" | sed -n 's#^Location: .*/commande/\(C-[0-9A-Z]\{16\}\)$#\1#p')"
    [ -n "$reference" ] || echec "la commande $i est refusée."
    references+=("$reference")
    if [ "$i" -lt 12 ]; then attendu=$((3000 * (i % 4) + 800 * (i / 4 + 1))); else attendu=$((800 * (i - 8))); fi
    total="$(sql orders "SELECT total_cents FROM orders WHERE reference = '$reference'")"
    [ "$total" = "$attendu" ] || faux="$faux $i:$total"
done
verifier 'seize commandes, chacune son montant' '' "$faux"
verifier 'seize références différentes' 16 "$(printf '%s\n' "${references[@]}" | sort -u | wc -l | tr -d ' ')"
for reference in "${references[@]}"; do attendre 60 "$reference à payer" a_payer "$reference"; done

# Chaque ligne du journal porte l'identifiant de sa propre commande : autant de lignes pour chacune, aucune autre.
par_commande() { # service : « nombre identifiant », par identifiant de corrélation
    compose logs --no-log-prefix "$1" | sed -n 's/.*"correlation_id":"\([^"]*\)".*/\1/p' | sort | uniq -c
}
identifiants() { sql orders "SELECT id FROM orders $1 ORDER BY id"; }
journal="$(par_commande orders)"
verifier 'boutique : un correlation_id par commande passée' "$(identifiants '')" "$(awk '{ print $2 }' <<<"$journal")"
verifier 'boutique : autant de lignes pour chacune' 1 "$(awk '{ print $1 }' <<<"$journal" | sort -u | wc -l | tr -d ' ')"
for reference in "${references[@]}"; do
    paiement="$(sql payment "SELECT bank_id FROM payment WHERE order_id = '$(sql orders "SELECT id FROM orders WHERE reference = '$reference'")'")"
    curl --silent --max-time 60 --output /dev/null --header "Origin: $banque" --data '_token=csrf-token&action=pay' "$banque/payer/$paiement" &
done
wait
for reference in "${references[@]}"; do attendre 60 "$reference confirmée" confirmee "$reference"; done
journal="$(par_commande payment)"
verifier 'paiement : un correlation_id par webhook reçu' "$(identifiants "WHERE status = 'confirmed'")" "$(awk '{ print $2 }' <<<"$journal")"
verifier 'paiement : autant de lignes pour chacun' 1 "$(awk '{ print $1 }' <<<"$journal" | sort -u | wc -l | tr -d ' ')"

etape 'La base perdue puis revenue'
chauffer() {
    verifier "$1 : la boutique" '300 200' "$(paralleles "$boutique/commande/$premiere?[1-300]")"
    verifier "$1 : le paiement" '100 200' "$(compose exec -T payment curl --silent --max-time 60 --parallel --parallel-max 50 \
        --output /dev/null --write-out '%{http_code}\n' 'http://127.0.0.1:8080/sante/pret?[1-100]' | sort | uniq -c | xargs)"
}
chauffer 'avant'
base="$(compose ps -q postgres)"
compose stop postgres
demander "$boutique/commande/$premiere"
muette 500 'Une erreur est survenue'
demander "$boutique/sante/vivant"
verifier 'base coupée : le site reste vivant' 200 "$statut"
demander "$boutique/sante/pret"
verifier 'base coupée : et le dit' 503 "$statut"
docker start "$base" >/dev/null
compose up -d --wait postgres
chauffer 'après un arrêt'
docker kill "$base" >/dev/null
docker start "$base" >/dev/null
compose up -d --wait postgres
chauffer 'après un arrêt brutal'
sql postgres "SELECT COUNT(pg_terminate_backend(pid)) FROM pg_stat_activity WHERE usename IN ('orders', 'payment')" >/dev/null
chauffer 'après des connexions coupées'

etape 'Les journaux de production'
sql orders 'ALTER TABLE orders ADD CONSTRAINT refus_du_site CHECK (total_cents < 0) NOT VALID' >/dev/null
commander --data-urlencode 'quantities[TASSE]=1' --data-urlencode 'email=prive-erreur@exemple.fr'
muette 500 'Une erreur est survenue'
sql orders 'ALTER TABLE orders DROP CONSTRAINT refus_du_site' >/dev/null
# Une erreur d'un worker : PostgreSQL décrit la ligne refusée, avec l'email et la référence.
sql notification 'ALTER TABLE customer ADD CONSTRAINT refus_du_worker CHECK (false) NOT VALID' >/dev/null
commander --data-urlencode 'quantities[TASSE]=1' --data-urlencode 'email=prive-worker@exemple.fr'
verifier 'commande pendant l’erreur du worker' 303 "$statut"
le_worker_le_dit() { [[ "$(compose logs --no-log-prefix notification-worker)" == *refus_du_worker* ]]; }
attendre 60 'l’erreur du worker au journal' le_worker_le_dit
sql notification 'ALTER TABLE customer DROP CONSTRAINT refus_du_worker' >/dev/null
demander "$boutique/%63ommande/$premiere" --header "Referer: $boutique/commande/$premiere"
demander "$banque/payer/$paiement?retour=$boutique/commande/$premiere"

printf '%s\n' prive-premier prive-gros prive-erreur prive-worker >>"$prives"
sql orders 'SELECT reference FROM orders' >>"$prives"
cut -d= -f2- "$temporaire/secrets.env" >>"$prives"
printf '%s\n' "$ESSAIS_AMQP_PASSWORD" "$ESSAIS_DB_PASSWORD" >>"$prives"
compose logs --no-color >"$temporaire/journaux"
# D'abord la preuve que ces erreurs et ces requêtes sont bien dans ce qui est lu.
contient 'accès : la commande, sans son adresse' '"uri":"/commande"' "$(cat "$temporaire/journaux")"
messages="$({ grep '^notification-worker' "$temporaire/journaux" || true; } | { grep '"channel":"messenger"' || true; })"
contient 'canal messenger : l’erreur du worker' 'refus_du_worker' "$messages"
contient 'canal messenger : la ligne refusée est masquée' 'DETAIL: …' "$messages"
contient 'journal du site : le refus' 'refus_du_site' "$({ grep '^orders-' "$temporaire/journaux" || true; })"
code=0
sans_fuite "$prives" "$temporaire/journaux" || code=$?
verifier 'aucun email, référence ni secret dans les journaux' 0 "$code"
verifier 'aucune écriture refusée' '' "$({ grep -ioE 'read-only file system|permission denied|failed to save|could not be saved' "$temporaire/journaux" || true; } | sort | uniq -c)"

# Cherche les emails, références et secrets connus dans les journaux de tous les conteneurs de la pile.
chercher_les_fuites() { # description
    local code=0
    cp "$prives" "$temporaire/prives-connus"
    sql orders 'SELECT reference FROM orders' >>"$temporaire/prives-connus"
    compose logs --no-color >"$temporaire/journaux"
    sans_fuite "$temporaire/prives-connus" "$temporaire/journaux" || code=$?
    verifier "$1 : aucun email, référence ni secret dans les journaux" 0 "$code"
}

etape 'Derrière un vrai proxy déclaré, en https'
# Un Caddy devant les deux sites, avec son propre certificat. Mal élevé exprès : il ajoute à chaque demande un
# X-Forwarded-Host étranger, qui doit rester sans effet.
port_boutique="$GRAFANA_PORT"
port_banque="$((GRAFANA_PORT + 1))"
https_boutique="https://boutique.test:$port_boutique"
https_banque="https://banque.test:$port_banque"
cat >"$temporaire/proxy.caddyfile" <<PROXY
{
    admin off
    auto_https disable_redirects
    skip_install_trust
}
$https_boutique {
    tls internal
    reverse_proxy orders:8080 {
        header_up X-Forwarded-Host pirate.example
    }
}
$https_banque {
    tls internal
    reverse_proxy bank:8080 {
        header_up X-Forwarded-Host pirate.example
    }
}
PROXY
chmod 644 "$temporaire/proxy.caddyfile"
docker run -d --name "$COMPOSE_PROJECT_NAME-proxy" --network "${COMPOSE_PROJECT_NAME}_default" \
    -p "127.0.0.1:$port_boutique:$port_boutique" -p "127.0.0.1:$port_banque:$port_banque" \
    --volume "$temporaire/proxy.caddyfile:/etc/proxy.caddyfile:ro" --entrypoint frankenphp \
    "$(image orders)" run --config /etc/proxy.caddyfile --adapter caddyfile >/dev/null
adresse_du_proxy="$(docker inspect --format '{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}' "$COMPOSE_PROJECT_NAME-proxy")"
[ -n "$adresse_du_proxy" ] || echec 'le proxy n’a pas d’adresse.'
refus 'adresse en https sans proxy déclaré' 'SYMFONY_TRUSTED_PROXIES : est vide' '' \
    env "SHOP_PUBLIC_URL=$https_boutique" docker compose run --rm --no-deps -T orders-migrate
export SHOP_PUBLIC_URL="$https_boutique" BANK_PUBLIC_URL="$https_banque" SYMFONY_TRUSTED_PROXIES="$adresse_du_proxy"
compose up -d --wait

par_le_proxy=(--resolve "boutique.test:$port_boutique:127.0.0.1" --resolve "banque.test:$port_banque:127.0.0.1" --insecure)
formulaire() { # adresse du formulaire, origine, options de curl
    local adresse="$1" origine="$2"
    shift 2
    demander "$adresse" --header "Origin: $origine" --data-urlencode _token=csrf-token \
        --data-urlencode "form_id=$(identifiant_de_formulaire)" --data-urlencode 'quantities[TASSE]=1' \
        --data-urlencode 'email=prive-proxy@exemple.fr' "$@"
}
echo prive-proxy >>"$prives"
le_proxy_repond() { demander "$https_boutique/" "${par_le_proxy[@]}" && [ "$statut" = 200 ]; }
attendre 30 'la boutique derrière le proxy' le_proxy_repond
sans 'X-Forwarded-Host étranger sans effet sur la boutique' pirate.example "$(cat "$temporaire/corps")"
formulaire "$https_boutique/commander" "$https_boutique" "${par_le_proxy[@]}"
verifier 'formulaire en https accepté' 303 "$statut"
reference="$(entete Location | sed -n 's#.*/commande/\(C-[0-9A-Z]\{16\}\)$#\1#p')"
[ -n "$reference" ] || echec 'le formulaire en https ne donne pas de référence.'
sans 'la redirection reste chez la boutique' pirate.example "$(entete Location)"
# Le port publié, sans passer par le proxy : les mêmes en-têtes, venus d'ailleurs, ne sont pas crus.
formulaire "$boutique/commander" "$https_boutique" --header "Host: boutique.test:$port_boutique" --header 'X-Forwarded-Proto: https'
verifier 'sans le proxy, « https » annoncé par le visiteur n’est pas cru' 422 "$statut"
a_payer_en_https() { demander "$https_boutique/commande/$reference" "${par_le_proxy[@]}" && grep -q '<p class="status to_pay"' "$temporaire/corps"; }
attendre 60 'la commande à payer, derrière le proxy' a_payer_en_https
lien="$(sed -n "s#.*href=\"\($https_banque/payer/[^\"]*\)\".*#\1#p" "$temporaire/corps" | sed 's/&amp;/\&/g')"
contient 'elle mène à la banque en https' "$https_banque/payer/" "$lien"
demander "$lien" "${par_le_proxy[@]}"
verifier 'page de la banque derrière le proxy' 200 "$statut"
contient 'sa CSP permet le retour vers la boutique en https' "form-action 'self' $https_boutique;" "$(entete Content-Security-Policy)"
sans 'X-Forwarded-Host étranger sans effet sur la banque' pirate.example "$(cat "$temporaire/corps")"
demander "$lien" "${par_le_proxy[@]}" --header "Origin: $https_banque" --data '_token=csrf-token&action=pay'
verifier 'paiement accepté en https' 303 "$statut"
demander "$lien" "${par_le_proxy[@]}"
contient 'retour vers la boutique, en https' "href=\"$https_boutique/commande/$reference\"" "$(cat "$temporaire/corps")"
confirmee_en_https() { demander "$https_boutique/commande/$reference" "${par_le_proxy[@]}" && grep -q '<p class="status confirmed"' "$temporaire/corps"; }
attendre 60 'la commande confirmée, derrière le proxy' confirmee_en_https
chercher_les_fuites 'derrière le proxy'
docker rm -f "$COMPOSE_PROJECT_NAME-proxy" >/dev/null
unset SHOP_PUBLIC_URL BANK_PUBLIC_URL SYMFONY_TRUSTED_PROXIES

etape 'La pile d’essai : le bilan, avec la surcharge tests/compose.essais.yaml'
compose down --volumes --remove-orphans
avec_essais
compose up -d --wait
contient 'témoin : le compte « essais » se voit quand il existe' essais "$(compose exec -T rabbitmq rabbitmqctl -q list_users)"
reference="$(parcours commander "camille.$RANDOM$RANDOM@exemple.fr" THEIERE=1 TASSE=2)"
parcours attendre "$reference" to_pay 60
parcours banque "$reference" pay
parcours attendre "$reference" confirmed 60
parcours annuler "$reference"
parcours attendre "$reference" cancelled
parcours calme 120
bilan --final

etape 'Arrêter la pile en plein travail ne perd rien'
arreter() { # tout doit sortir avec le code 0 : 137 dirait qu'un conteneur a été tué faute d'avoir fini
    local debut=$SECONDS
    compose stop
    echo "Pile arrêtée en $((SECONDS - debut)) s."
    tous_les_conteneurs
    codes="$(docker inspect --format '{{.Name}} {{.State.ExitCode}}' $conteneurs)" || echec 'les conteneurs ne se lisent pas.'
    verifier 'chaque conteneur s’arrête de lui-même' '' "$({ grep -v ' 0$' <<<"$codes" || true; })"
}
# Un verrou retient le Stock au milieu de son premier message : les autres attendent derrière lui.
compose exec -T postgres psql -U postgres -d stock -qc "SET application_name = 'verrou'; BEGIN; LOCK TABLE stock_item IN ACCESS EXCLUSIVE MODE; SELECT pg_sleep(60)" >/dev/null 2>&1 &
retenir=$!
verrou_pris() { [ "$(sql postgres "SELECT COUNT(*) FROM pg_stat_activity WHERE application_name = 'verrou' AND wait_event = 'PgSleep'")" = 1 ]; }
attendre 10 'le verrou' verrou_pris
for i in $(seq 1 15); do
    curl --silent --max-time 60 --header "Origin: $boutique" --data-urlencode _token=csrf-token \
        --data-urlencode "form_id=$(identifiant_de_formulaire)" --data-urlencode 'quantities[TASSE]=1' \
        --data-urlencode "email=arret-$i@exemple.fr" --output /dev/null --dump-header "$temporaire/pages/arret-$i" "$boutique/commander" &
    envois[i]=$!
done
wait "${envois[@]}"
retenu() { [ "$(sql postgres "SELECT COUNT(*) > 0 FROM pg_stat_activity WHERE datname = 'stock' AND usename = 'stock' AND wait_event_type = 'Lock'")" = t ]; }
attendre 30 'le Stock au milieu d’un message' retenu
# Le verrou est rendu pendant que Docker attend le worker.
{ sleep 3; sql postgres "SELECT COUNT(pg_terminate_backend(pid)) FROM pg_stat_activity WHERE application_name = 'verrou'" >/dev/null; } &
liberer=$!
arreter
wait "$liberer" || rate 'le verrou n’a pas été rendu avant l’arrêt de la base.'
wait "$retenir" || true
compose up -d --wait
references=()
for i in $(seq 1 15); do
    references+=("$(tr -d '\r' <"$temporaire/pages/arret-$i" | sed -n 's#^Location: .*/commande/\(C-[0-9A-Z]\{16\}\)$#\1#p')")
done
for reference in "${references[@]}"; do attendre 90 "$reference à payer" a_payer "$reference"; done
echo 'OK : quinze commandes passées pendant l’arrêt, toutes réservées après lui.'
for reference in "${references[@]}"; do
    paiement="$(sql payment "SELECT bank_id FROM payment WHERE order_id = '$(sql orders "SELECT id FROM orders WHERE reference = '$reference'")'")"
    curl --silent --max-time 60 --output /dev/null --header "Origin: $banque" --data '_token=csrf-token&action=pay' "$banque/payer/$paiement"
done
arreter
compose up -d --wait
for reference in "${references[@]}"; do attendre 90 "$reference confirmée" confirmee "$reference"; done
parcours calme 120
bilan --final
# Les annulations, l'arrêt en plein travail et les reprises ont écrit dans d'autres journaux que ceux déjà lus.
printf 'arret-\ncamille.\n' >>"$prives"
chercher_les_fuites 'pile d’essai'

etape 'La mémoire de la pile de production'
docker stats --no-stream --format '{{.Name}} {{.MemUsage}}' $(compose ps -q | { grep -v "^$" || true; }) |
    awk '!/system-tests/ { v = $2 + 0; if ($2 ~ /GiB/) v *= 1024; total += v; n++; print } END { printf "Total : %d Mio, %d conteneurs\n", total, n }'

[ "$ecarts" -eq 0 ] || echec "$ecarts écarts."
echo "Images vérifiées en $SECONDS s."
