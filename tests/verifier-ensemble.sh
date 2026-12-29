#!/usr/bin/env bash
# Tous les essais d'ensemble sur une pile neuve : RabbitMQ seul, puis les quatre services, puis les traces, allumées et
# sans Tempo. Cherche enfin un email ou une référence dans tous les journaux. Environ six minutes.
source "$(dirname "${BASH_SOURCE[0]}")/commun.sh" ensemble 8284

etape 'RabbitMQ seul : ses files, ses échangeurs et les droits de chaque compte'
compose up -d --wait rabbitmq
essais vendor/bin/phpunit --testsuite rabbitmq

etape 'Toute la pile, sans traces'
compose up -d --wait
essais vendor/bin/phpunit --exclude-group traces

memoire() { docker stats --no-stream --format '{{.Name}} {{.MemUsage}}' $(compose ps -q) | awk '{ v = $2 + 0; if ($2 ~ /GiB/) v *= 1024; total += v; print } END { printf "Total : %d Mio, %d conteneurs\n", total, NR }'; }
memoire

etape 'Avec les traces'
export OTEL_SDK_DISABLED=false
compose --profile traces up -d --wait
essais vendor/bin/phpunit --group traces
memoire
for adresse in "$ORDERS_PORT/" "$BANK_PORT/sante/vivant" "$MAILPIT_PORT/" "$GRAFANA_PORT/api/health"; do
    curl --fail --silent --max-time 5 --output /dev/null "http://127.0.0.1:$adresse" || echec "rien ne répond sur 127.0.0.1:$adresse."
done
# Grafana sait lire la trace, et pas seulement s'afficher.
trace="$(sql orders 'SELECT id FROM orders ORDER BY placed_at DESC LIMIT 1' | tr -d -)"
curl --fail --silent --max-time 10 "http://127.0.0.1:$GRAFANA_PORT/api/datasources/proxy/uid/tempo/api/v2/traces/$trace" | grep -q 'order.placed.v1' || echec 'Grafana ne lit pas la trace.'

etape 'Traces allumées, Tempo arrêté'
compose stop tempo
reference="$(parcours commander "camille.$RANDOM$RANDOM@exemple.fr" TASSE=1)"
parcours attendre "$reference" to_pay
parcours banque "$reference" pay
parcours attendre "$reference" confirmed
parcours calme
bilan --final
[ "$(compose logs --no-color | grep -c 'Traces non envoy')" -gt 0 ] || echec "aucun service n'a dit que Tempo ne répond pas."

etape 'Aucun email ni aucune référence dans les journaux'
prives="$(mktemp)"
# Le début de l'adresse suffit, et se trouve aussi dans une adresse écrite avec « %40 ». Une ligne vide trouverait tout.
{ sql orders 'SELECT reference FROM orders'; sql notification "SELECT split_part(email, '@', 1) FROM customer WHERE email IS NOT NULL"; } | grep . >"$prives"
[ "$(wc -l <"$prives")" -gt 20 ] || echec "trop peu d'emails et de références à chercher."
journaux="$(mktemp)"
docker compose --profile '*' logs --no-color >"$journaux" 2>&1
cat services/*/var/log/dev.log >>"$journaux"
grep -qF -f "$prives" <<<"/commande/$reference" || echec 'le filtre ne trouve rien.'
# Le même filtre trouve l'identifiant interne : les journaux sont bien ceux de ces commandes.
suivi="$(LC_ALL=C grep -cF "$(parcours identifiant "$reference")" "$journaux")"
if LC_ALL=C grep -F -f "$prives" "$journaux" | cut -c1-300 | head -5 | grep .; then
    echec 'une donnée personnelle est dans un journal.'
fi
echo "$(wc -l <"$prives") emails et références cherchés dans $(wc -l <"$journaux") lignes, dont $suivi de la dernière commande : aucun trouvé."
rm "$prives" "$journaux"

etape 'Tout est juste'
