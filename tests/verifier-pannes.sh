#!/usr/bin/env bash
# Une panne par ligne du tableau « Pannes », avec les images de production : ce que le client voit pendant, puis la suite
# au retour, sans autre geste que de rallumer. Environ quatre minutes.
# La banque arrêtée demande deux minutes à elle seule : ce cas a sa pile, et tourne en même temps (« verifier-pannes.sh banque »).
ici="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
cas="${1:-tous}"
case "$cas" in
    tous) source "$ici/commun.sh" pannes 8684 ;;
    banque) source "$ici/commun.sh" pannes-banque 8784 ;;
    *) echo "Usage : bash tests/verifier-pannes.sh [banque]" >&2; exit 64 ;;
esac

pile_de_production
avec_essais
etat() { sql orders "SELECT status || COALESCE(' ' || reason, '') FROM orders WHERE id = '$1'"; }
attend_dans() { [ "$(prets "$1")" -ge "${2:-1}" ]; }
# Le client attend déjà devant la page : son délai court dès le retour du service, pendant que « up » attend encore.
payer_des_que_possible() { parcours payer "$1" 120 & payeur=$!; }
bien_payee() { wait "$payeur" || echec "la commande n'a pas pu être payée."; parcours attendre "$1" confirmed; }
disponibles() { sql stock "SELECT available FROM stock_item WHERE ref = '$1'"; }

if [ "$cas" = banque ]; then
    compose up -d --wait
    etape 'Banque arrêtée : nouvelles tentatives, puis échec et articles remis en stock'
    couper stop bank
    reference="$(commander BOITE=2)"
    id="$(parcours identifiant "$reference")"
    reservee() { [ "$(disponibles BOITE)" = 8 ]; }
    attendre 30 'les deux boîtes réservées' reservee
    debut=$SECONDS
    parcours attendre "$reference" refused 180
    abandon=$((SECONDS - debut))
    # Un refus immédiat ne serait pas un abandon après des nouvelles tentatives.
    [ "$abandon" -ge 90 ] || echec "refusée après $abandon s seulement."
    [ "$(sql payment "SELECT reason FROM payment WHERE order_id = '$id'")" = unreachable ] || echec "Paiement donne une autre raison que la banque injoignable."
    rendue() { [ "$(disponibles BOITE)" = 10 ]; }
    attendre 30 'les deux boîtes remises en stock' rendue
    compose up -d --wait bank
    temoin="$(commander)"
    parcours payer "$temoin"
    parcours attendre "$temoin" confirmed
    parcours calme 120
    bilan_juste 2
    echo "Abandon après $abandon s."
    exit 0
fi

# Son journal est montré en entier à la fin. Un échec d'ici l'arrête, et il range alors sa pile.
bash "$ici/verifier-pannes.sh" banque >"$temporaire/banque" 2>&1 &
a_part=$!
arreter_la_banque() {
    kill "$a_part" 2>/dev/null || return 0
    # Son bash n'écoute qu'une fois sa commande en cours finie, jusqu'à trois minutes : sans ses conteneurs, elle finit.
    docker ps -q --filter "label=com.docker.compose.project=$COMPOSE_PROJECT_NAME-banque" | xargs docker kill >/dev/null 2>&1 || true
    wait "$a_part" || true
}
trap 'code=$?; arreter_la_banque; menage "$code"' EXIT

etape 'Une pile neuve'
compose up -d --wait

for geste in stop kill; do
    etape "RabbitMQ coupé ($geste) : on peut toujours commander, la suite reprend au retour"
    couper "$geste" rabbitmq
    # « commander » exige la réponse 303.
    reference="$(commander)"
    id="$(parcours identifiant "$reference")"
    sleep 5
    [ "$(etat "$id")" = checking ] || echec "la commande est « $(etat "$id") » sans RabbitMQ."
    [ "$(sql orders "SELECT COUNT(*) > 0 FROM messenger_messages WHERE queue_name = 'outbox'")" = t ] || echec "rien n'attend dans l'outbox de Commande."
    payer_des_que_possible "$reference"
    compose up -d --wait rabbitmq
    bien_payee "$reference"
done
parcours calme 120
bilan_juste 2

etape 'Stock arrêté : la commande reste en vérification, puis avance'
couper stop stock-worker
reference="$(commander)"
attendre 20 'l’événement dans la file de Stock' attend_dans stock
sleep 3
parcours attendre "$reference" checking 1
payer_des_que_possible "$reference"
compose up -d --wait stock-worker
bien_payee "$reference"
parcours calme 120
bilan_juste 3

etape 'Paiement arrêté : la banque répète son webhook ; un paiement trop tardif est remboursé'
tardive="$(commander)"
id="$(parcours identifiant "$tardive")"
parcours attendre "$tardive" to_pay
parcours banque "$tardive" late
non_recus() { journal bank-worker 'non reçu' | wc -l; }
# Un webhook trop lent d'un cas d'avant ne compte pas.
deja="$(non_recus)"
couper stop payment payment-worker payment-jobs
pendant="$(commander)"
repete() { [ "$(non_recus)" -ge "$((deja + 2))" ]; }
attendre 60 'un webhook répété' repete
parcours attendre "$pendant" checking 1
payer_des_que_possible "$pendant"
compose up -d --wait payment payment-worker payment-jobs
bien_payee "$pendant"
parcours attendre "$tardive" refused 60
rembourse() { [ "$(sql payment "SELECT refund FROM payment WHERE order_id = '$id'")" = done ]; }
attendre 60 'le remboursement' rembourse
parcours calme 120
bilan_juste 5

etape 'Notification arrêtée : la vente continue, les emails partent plus tard'
couper stop notification-worker
reference="$(commander)"
id="$(parcours identifiant "$reference")"
parcours payer "$reference"
parcours attendre "$reference" confirmed
attendre 20 'les deux événements dans la file de Notification' attend_dans notification 2
[ "$(sql notification "SELECT COUNT(*) FROM customer WHERE order_id = '$id'")" = 0 ] || echec 'Notification connaît déjà le client.'
compose up -d --wait notification-worker
parcours calme 120
bilan_juste 6

etape 'PostgreSQL arrêté : tout s’arrête, sans perte'
en_cours="$(commander)"
couper stop postgres
# L'accueil, qui ne lit pas la base, répond encore ; commander, non.
if reponse="$(commander 2>&1)"; then echec 'une commande est acceptée sans la base.'; fi
grep -qE 'réponse 5[0-9][0-9]' <<<"$reponse" || echec "sans la base, la boutique ne répond pas par une erreur 5xx : $reponse"
sleep 10
compose up -d --wait postgres
# Payée à temps ou non, selon ce que la coupure a laissé du délai : le bilan juge l'argent et les articles.
suite="$(commander)"
parcours payer "$suite" 60
parcours attendre "$suite" confirmed
parcours calme 180
bilan_juste 8
[ "$(etat "$(parcours identifiant "$en_cours")")" != checking ] || echec "la commande d'avant la coupure n'a pas avancé."

etape 'La banque arrêtée, dans sa propre pile'
code=0
wait "$a_part" || code=$?
cat "$temporaire/banque"
[ "$code" = 0 ] || echec "le cas de la banque a échoué, code $code."
etape 'Les six pannes sont passées'
