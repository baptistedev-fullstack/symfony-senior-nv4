#!/usr/bin/env bash
# Les trois façons de perdre un message vues à l'essai préalable, et une commande témoin après chacune. Attendu : 0 perdu.
# Environ quatre minutes, avec les images de production.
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

etape 'Deux cents messages en attente de relance, puis RabbitMQ tué'
couper stop stock-worker
parcours lot 200 TASSE=1
attendre 60 'deux cents commandes dans la file de Stock' tous_prets 200
# Stock ne peut plus ouvrir sa base : le premier message part en relance, et le service crée sa file de délai.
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
temoin 207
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
temoin 209
echo '0 perdu sur 1.'

etape 'Rien n’est perdu'
