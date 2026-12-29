#!/usr/bin/env bash
# Coupe ce qu'un essai lancé dans un conteneur ne peut pas couper, puis demande au bilan si tout est resté juste.
# Une base arrêtée, quatre workers tués en plein travail, un identifiant de message réutilisé. Environ cinq minutes, avec les images de production.
source "$(dirname "${BASH_SOURCE[0]}")/commun.sh" coupures 8184

pile_de_production
avec_essais

etape 'Une pile neuve'
compose up -d --wait
code=0
bilan --final || code=$?
[ "$code" = 2 ] || echec "code $code, et non 2 : sans commande, aucun bilan n'est possible."

commander() { parcours commander "camille.$RANDOM$RANDOM@exemple.fr" TASSE=1; }
journal() { compose logs --no-color --no-log-prefix "$1" | { grep -F "$2" || true; }; }
prets() { compose exec -T rabbitmq rabbitmqctl -q list_queues name messages_ready | awk -v file="$1" '$1 == file { print $2 }'; }

etape 'PostgreSQL coupé 90 secondes, un événement et un appel à la banque en main'
# La banque, figée, retient l'appel : la base disparaît pendant ce travail de Paiement.
compose pause bank
retenue="$(commander)"
appel_en_cours() { [ "$(sql payment "SELECT COUNT(*) FROM messenger_messages WHERE queue_name = 'bank_requests' AND delivered_at IS NOT NULL")" = 1 ]; }
attendre 20 'l’appel à la banque' appel_en_cours
compose stop stock-worker
reference="$(commander)"
id="$(parcours identifiant "$reference")"
un_evenement_attend() { [ "$(prets stock)" = 1 ]; }
attendre 20 'l’événement dans la file de Stock' un_evenement_attend
attendre 20 'un nouvel appel à la banque' appel_en_cours
compose stop postgres
# Sans « start », qui attendrait la base : le worker la trouve coupée.
docker start "$(compose ps -aq stock-worker)" >/dev/null
sleep 90
relances="$(journal stock-worker "$id" | grep -c 'Sending for retry' || true)"
# Cinq relances ordinaires durent moins de 40 s : au-delà, le message attend bien sans les user.
[ "$relances" -gt 5 ] || echec "le worker n'a essayé que $relances fois pendant la coupure."
compose unpause bank
# La base seule, et plus aucun geste ensuite : les workers, jugés malades pendant la coupure, doivent guérir sans aide.
compose up -d --wait postgres
parcours payer "$reference" 60
[ "$(sql stock "SELECT COUNT(*) FROM reservation WHERE order_id = '$id'")" = 1 ] || echec 'pas de réservation.'
traites="$(journal stock-worker "$id" | grep -c 'OrderPlaced was handled successfully' || true)"
[ "$traites" = 1 ] || echec "l'événement a été traité $traites fois, et non une."
parcours attendre "$reference" confirmed
# Sa date limite est passée pendant la coupure : l'appel reprend, puis le délai la refuse.
parcours attendre "$retenue" refused 120
parcours calme 120
bilan --final
for service in orders stock payment notification; do
    [ "$(sql "$service" "SELECT COUNT(*) FROM messenger_messages WHERE queue_name = 'failed'")" = 0 ] || echec "un message de $service est dans « failed »."
done
echo "Relancé $relances fois pendant la coupure, traité ensuite."

etape 'Quatre workers tués en plein traitement'
# Un verrou sur la ligne ou la table retient le handler après sa réception, au milieu de sa transaction.
retenir() {
    compose exec -T postgres psql -U postgres -d "$1" -qc "SET application_name = 'verrou'; BEGIN; $2; SELECT pg_sleep(60)" >/dev/null 2>&1 &
    attendre 10 "le verrou sur $1" verrou_pris "$1"
}
verrou_pris() { [ "$(sql postgres "SELECT COUNT(*) FROM pg_stat_activity WHERE datname = '$1' AND application_name = 'verrou' AND wait_event = 'PgSleep'")" = 1 ]; }
retenu() { [ "$(sql postgres "SELECT COUNT(*) > 0 FROM pg_stat_activity WHERE datname = '$1' AND usename = '$1' AND wait_event_type = 'Lock'")" = t ]; }
tuer_en_plein_travail() {
    local service tues=()
    for service in "$@"; do
        attendre 20 "$service-worker au milieu d'un message" retenu "$service"
        tues+=("$(compose ps -q "$service-worker")")
    done
    docker kill "${tues[@]}" >/dev/null
    sql postgres "SELECT COUNT(pg_terminate_backend(pid)) FROM pg_stat_activity WHERE application_name = 'verrou'" >/dev/null
    docker start "${tues[@]}" >/dev/null
}
retenir stock 'LOCK TABLE stock_item IN ACCESS EXCLUSIVE MODE'
retenir payment 'LOCK TABLE payment IN ACCESS EXCLUSIVE MODE'
retenir notification 'LOCK TABLE customer IN ACCESS EXCLUSIVE MODE'
reference="$(commander)"
tuer_en_plein_travail stock payment notification
parcours attendre "$reference" to_pay 60
id="$(parcours identifiant "$reference")"
retenir orders "SELECT 1 FROM orders WHERE id = '$id' FOR UPDATE"
parcours banque "$reference" pay
tuer_en_plein_travail orders
parcours attendre "$reference" confirmed 60
parcours calme 120
bilan --final

etape 'Un identifiant de message réutilisé : le bilan doit crier'
reference="$(commander)"
parcours payer "$reference"
parcours attendre "$reference" confirmed
parcours calme
id="$(parcours identifiant "$reference")"
compose stop orders-relay
parcours annuler "$reference"
# Stock annonce autre chose sous l'identifiant de l'annulation : Paiement la prendra pour un doublon.
message="$(parcours outbox "$reference" order.cancelled.v1)"
parcours publier stock stock.reserved.v1 "$reference" "$message"
retenu_par_l_inbox() { [ "$(sql payment "SELECT COUNT(*) FROM messenger_inbox WHERE message_id = '$message'")" = 1 ]; }
attendre 20 'le faux message dans l’inbox de Paiement' retenu_par_l_inbox
compose start orders-relay
parcours calme 120
code=0
texte="$(bilan --final)" || code=$?
echo "$texte"
case "$code" in
    1) ;;
    2) echec "aucun bilan n'a été possible." ;;
    *) echec "code $code, et non 1 : le bilan ne voit pas l'argent gardé." ;;
esac
grep -qF "FAUX — Commande $id : 800 centimes encaissés, 0 rendus." <<<"$texte" || echec "le bilan ne dit pas pourquoi."

etape 'La réparation : Commande annonce encore son annulation, sous un nouvel identifiant'
parcours publier orders order.cancelled.v1 "$reference"
parcours calme 120
bilan --final

etape 'Tout est resté juste'
