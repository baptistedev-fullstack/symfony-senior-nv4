#!/usr/bin/env bash
# Quatre façons de perdre un message, et une commande témoin après chacune. Attendu : 0 perdu.
# Environ six minutes, avec les images de production.
source "$(dirname "${BASH_SOURCE[0]}")/commun.sh" pertes 8884

pile_de_production
avec_essais
recus() { sql stock 'SELECT COUNT(*) FROM reservation'; }
tous_prets() { [ "$(prets stock)" = "$1" ]; }
temoin() { # commandes déjà passées, témoin compris
    local reference
    # Une boîte : les tasses sont toutes prises par les deux cents commandes.
    reference="$(commander BOITE=1)"
    parcours payer "$reference" 60
    parcours attendre "$reference" confirmed
    parcours calme 240
    bilan_juste "$1"
    [ "$(recus)" = "$1" ] || echec "Stock a répondu à $(recus) commandes, et non à $1."
}

etape 'Un service jamais démarré avant les commandes'
compose up -d --wait --scale stock-migrate=0 --scale stock-worker=0 --scale stock-relay=0
[ -z "$(compose ps -aq stock-worker stock-relay stock-migrate)" ] || echec 'Stock a déjà été démarré.'
parcours lot 5 THEIERE=1
attendre 30 'cinq commandes dans la file de Stock' tous_prets 5
compose up -d --wait
temoin 6
echo '0 perdu sur 5.'

etape 'RabbitMQ tué juste après une première relance, cinq fois'
# Une file toute neuve oublie, dans sa première seconde, un message pourtant confirmé. Aucune relance ne doit en créer.
# Avant les autres cas, dont les relances auraient déjà créé les files.
# Le délai de paiement dépasse la durée d'un passage : une commande dont un message est perdu n'avance plus.
export PAYMENT_DELAY=PT75S
compose up -d --wait
arrivee() { # service, référence
    if [ "$1" = notification ]; then
        attendre 60 'le client' eval '[ "$(sql notification "SELECT COUNT(*) FROM customer WHERE order_id = '"'$id'"'")" = 1 ]'
    fi
    parcours attendre "$2" to_pay 60
}
perdus=0
passage() { # service, motif de la relance, SQL qui fait échouer, SQL qui répare
    local service="$1" base="${5:-postgres}" conteneur debut reference id
    couper stop "$service-worker"
    reference="$(commander BOITE=1)"
    id="$(parcours identifiant "$reference")"
    un_message() { [ "$(prets "$service")" -ge 1 ]; }
    attendre 30 "un message pour $service" un_message
    sql "$base" "$3" >/dev/null
    conteneur="$(compose ps -aq "$service-worker")"
    debut="$(date -u +%Y-%m-%dT%H:%M:%SZ)"
    docker start "$conteneur" >/dev/null
    # Après une relance, « cools down » : elle est écrite dans sa file, RabbitMQ l'a confirmée. Tué avant, il aurait encore
    # le message dans la file du service, et ce passage ne prouverait rien.
    relance() { docker logs --since "$debut" "$conteneur" 2>&1 | LC_ALL=C awk -v motif="$1" 'index($0, motif) { vue = 1 } vue && /cools down/ { ecrite = 1 } END { exit !ecrite }'; }
    # Sans pause entre deux regards : tout se joue dans la seconde.
    until relance "$2"; do [ "$SECONDS" -lt "$((debut_passage + 90))" ] || echec "aucune relance chez $service."; done
    docker kill "$(compose ps -q rabbitmq)" >/dev/null
    ! en_marche rabbitmq || echec 'RabbitMQ tourne encore.'
    sql "$base" "$4" >/dev/null
    compose up -d --wait rabbitmq
    compose up -d --wait
    # Entre parenthèses : un échec doit laisser jouer les autres passages.
    if (arrivee "$service" "$reference"); then
        parcours payer "$reference"
        parcours attendre "$reference" confirmed
    else
        perdus=$((perdus + 1))
    fi
}
for service in stock payment notification orders; do
    debut_passage=$SECONDS
    passage "$service" 'Sending for retry' "ALTER ROLE $service NOLOGIN" "ALTER ROLE $service LOGIN"
done
# La cinquième et dernière attente d'une erreur ordinaire : une autre file.
debut_passage=$SECONDS
passage stock 'Sending for retry #5' 'ALTER TABLE stock_item RENAME TO stock_item_essai' 'ALTER TABLE stock_item_essai RENAME TO stock_item' stock
echo "$perdus perdus sur 5."
[ "$perdus" = 0 ] || echec "$perdus messages perdus après leur première relance."
temoin 12
export PAYMENT_DELAY=PT10S
compose up -d --wait

etape 'Deux cents messages en attente de relance, puis RabbitMQ tué'
couper stop stock-worker
parcours lot 200 TASSE=1
attendre 60 'deux cents commandes dans la file de Stock' tous_prets 200
# Stock ne peut plus ouvrir sa base : le premier message part en relance.
sql postgres 'ALTER ROLE stock NOLOGIN' >/dev/null
# Sans Compose, qui rejouerait la migration.
docker start "$(compose ps -aq stock-worker)" >/dev/null
une_relance() { [ -n "$(journal stock-worker 'Sending for retry')" ]; }
attendre 30 'une première relance' une_relance
compose stop stock-worker
sleep 6
# Les relances durent cinq secondes : RabbitMQ est tué avant qu'elles finissent, et rallumé après.
ranges="$(parcours relancer stock)"
docker kill "$(compose ps -q rabbitmq)" >/dev/null
[ "$ranges" = 200 ] || echec "$ranges messages attendaient leur relance, et non 200."
! en_marche rabbitmq || echec 'RabbitMQ tourne encore.'
sleep 6
sql postgres 'ALTER ROLE stock LOGIN' >/dev/null
compose up -d --wait rabbitmq
compose up -d --wait stock-worker
echo 'Deux cents messages en relance quand RabbitMQ est mort.'
temoin 213
echo '0 perdu sur 200.'

etape 'Un seul message, à bout de relances, en main quand son worker et PostgreSQL s’arrêtent 35 secondes'
sql stock 'ALTER TABLE stock_item RENAME TO stock_item_essai' >/dev/null
reference="$(commander)"
id="$(parcours identifiant "$reference")"
essais_rates() { [ "$(journal stock-worker "$id" | grep -c 'Sending for retry' || true)" -ge 5 ]; }
attendre 60 'cinq relances usées' essais_rates
# La sixième et dernière fois arrive huit secondes après : le verrou l'attend.
sql stock 'ALTER TABLE stock_item_essai RENAME TO stock_item' >/dev/null
retenir stock 'LOCK TABLE stock_item IN ACCESS EXCLUSIVE MODE'
attendre 20 'le dernier essai, retenu' retenu stock
couper kill stock-worker
couper stop postgres
docker start "$(compose ps -aq stock-worker)" >/dev/null
sleep 35
compose up -d --wait postgres
attendre 60 'la réservation' eval '[ "$(sql stock "SELECT COUNT(*) FROM reservation WHERE order_id = '"'$id'"'")" = 1 ]'
temoin 215
echo '0 perdu sur 1.'

etape 'Rien n’est perdu'
