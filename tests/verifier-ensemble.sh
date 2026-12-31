#!/usr/bin/env bash
# Tous les essais d'ensemble sur une pile neuve : RabbitMQ seul, puis les quatre services, puis les traces, allumées et
# sans Tempo. Cherche enfin un email ou une référence dans tous les journaux. Huit à dix minutes.
source "$(dirname "${BASH_SOURCE[0]}")/commun.sh" ensemble 8284

# Un conteneur neuf charge tout son code au premier appel. Sur une machine chargée, le premier webhook dépasse alors les
# deux secondes que la banque lui laisse : elle le répète plus tard, et la date limite passe entre-temps.
# Une première commande, dont l'issue ne compte pas, prend ce temps à la place des essais.
chauffer() {
    local reference
    reference="$(commander)"
    parcours payer "$reference" 60
    parcours calme
}

etape 'RabbitMQ seul : ses files, ses échangeurs et les droits de chaque compte'
compose up -d --wait rabbitmq
essais vendor/bin/phpunit --testsuite rabbitmq

etape 'Toute la pile, sans traces'
compose up -d --wait
chauffer
essais vendor/bin/phpunit --exclude-group traces

memoire() { docker stats --no-stream --format '{{.Name}} {{.MemUsage}}' $(compose ps -q) | awk '{ v = $2 + 0; if ($2 ~ /GiB/) v *= 1024; total += v; print } END { printf "Total : %d Mio, %d conteneurs\n", total, NR }'; }
memoire

etape 'Avec les traces'
# Les traces recréent les conteneurs, et leurs journaux partiraient avec eux : ils sont gardés d'abord.
docker compose --profile '*' logs --no-color >"$temporaire/sans-traces" 2>&1 || echec 'les journaux des conteneurs ne se lisent pas.'
derniere_sans_traces="$(sql orders 'SELECT id FROM orders ORDER BY placed_at DESC LIMIT 1')"
# Rien ici n'essaie la date limite : le délai redevient assez long pour ne pas décider à la place de l'essai.
export OTEL_SDK_DISABLED=false PAYMENT_DELAY=PT5M
compose --profile traces up -d --wait
chauffer
essais vendor/bin/phpunit --group traces
memoire
for adresse in "$ORDERS_PORT/" "$BANK_PORT/sante/vivant" "$MAILPIT_PORT/" "$GRAFANA_PORT/api/health"; do
    curl --fail --silent --max-time 5 --output /dev/null "http://127.0.0.1:$adresse" || echec "rien ne répond sur 127.0.0.1:$adresse."
done
# Une page venue d'ailleurs ne lit pas les emails en faisant pointer son nom vers cette machine.
[ "$(curl --silent --max-time 5 --output /dev/null --write-out '%{http_code}' --header 'Host: pirate.example' "http://127.0.0.1:$MAILPIT_PORT/api/v1/messages")" = 403 ] || echec 'Mailpit répond à un autre nom que le sien.'
# Grafana sait lire la trace, et pas seulement s'afficher.
trace="$(sql orders 'SELECT id FROM orders ORDER BY placed_at DESC LIMIT 1' | tr -d -)"
curl --fail --silent --max-time 10 --output "$temporaire/trace" "http://127.0.0.1:$GRAFANA_PORT/api/datasources/proxy/uid/tempo/api/v2/traces/$trace" || echec 'Grafana ne répond pas.'
grep -qF 'order.placed.v1' "$temporaire/trace" || echec 'Grafana ne lit pas la trace.'

etape 'Traces allumées, Tempo arrêté'
compose stop tempo
reference="$(commander)"
parcours payer "$reference"
parcours attendre "$reference" confirmed
parcours calme
bilan --final
[ "$(compose logs --no-color | grep -c 'Traces non envoy')" -gt 0 ] || echec "aucun service n'a dit que Tempo ne répond pas."

etape 'Aucun email ni aucune référence dans les journaux'
prives="$temporaire/prives"
# Le début de l'adresse suffit, et se trouve aussi dans une adresse écrite avec « %40 ». Une ligne vide trouverait tout.
{ sql orders 'SELECT reference FROM orders'; sql notification "SELECT split_part(email, '@', 1) FROM customer WHERE email IS NOT NULL"; } | grep . >"$prives"
[ "$(wc -l <"$prives")" -gt 20 ] || echec "trop peu d'emails et de références à chercher."

# La recherche elle-même d'abord : une fuite se voit quelle que soit sa taille, et un journal vide ou absent n'est pas un succès.
attendu() {
    local code=0
    sans_fuite "$prives" "$2" 2>/dev/null || code=$?
    [ "$code" = "$1" ] || echec "la recherche rend $code, et non $1, pour $3."
}
temoin="$temporaire/temoin"
for lignes in 1 400 100000; do
    awk -v n="$lignes" -v ligne="GET /commande/$reference" 'BEGIN { for (i = 0; i < n; i++) print ligne }' >"$temoin"
    attendu 1 "$temoin" "$lignes lignes fautives"
done
echo 'rien à signaler' >"$temoin"
attendu 0 "$temoin" 'un journal propre'
: >"$temoin"
attendu 2 "$temoin" 'un journal vide'
attendu 2 "$temporaire/absent" 'un journal absent'

# Ce que la CI publierait d'un échec : les mêmes emails et références, masqués. Le reste de la ligne est gardé.
{ sql orders "SELECT 'GET /commande/' || reference FROM orders"; sql notification "SELECT 'a ' || email || ' b ' || replace(email, '@', '%40') || ' fin' FROM customer WHERE email IS NOT NULL"; } >"$temoin"
attendu 1 "$temoin" 'les emails et les références en clair'
masquer <"$temoin" >"$temoin-masque"
attendu 0 "$temoin-masque" 'les emails et les références masqués'
grep -qxF 'GET /commande/(référence)' "$temoin-masque" && grep -qxF 'a (email) b (email) fin' "$temoin-masque" || echec 'le masque ôte trop, ou pas assez.'

# Un journal à la fois : vide, il se cacherait derrière les autres.
docker compose --profile '*' logs --no-color >"$temporaire/conteneurs" 2>&1 || echec 'les journaux des conteneurs ne se lisent pas.'
id="$(parcours identifiant "$reference")"
for journal in "$temporaire/sans-traces" "$temporaire/conteneurs" services/{orders,stock,payment,notification}/var/log/dev.log tools/fake-bank/var/log/dev.log; do
    cherchee="$id"
    [ "$journal" != "$temporaire/sans-traces" ] || cherchee="$derniere_sans_traces"
    code=0
    sans_fuite "$prives" "$journal" || code=$?
    case "$code" in
        0) ;;
        1) echec "une donnée personnelle est dans $journal." ;;
        *) echec "rien n'a été cherché dans $journal." ;;
    esac
    # L'identifiant interne de la dernière commande y est : ce journal est bien celui de ces essais.
    suivi="$(LC_ALL=C grep -acF "$cherchee" "$journal")" || echec "$journal ne parle pas de la dernière commande."
    echo "$journal : $(wc -l <"$journal") lignes, dont $suivi de la dernière commande, aucune fuite."
done
echo "$(wc -l <"$prives") emails et références cherchés."

etape 'Tout est juste'
