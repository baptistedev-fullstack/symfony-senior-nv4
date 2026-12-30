#!/usr/bin/env bash
# Cinquante personnes commandent au même moment une boîte, dont il n'existe que dix : dix commandes confirmées, quarante
# refusées, aucune erreur 5xx, aucun interblocage. Deux workers par service. Environ deux minutes, images de production.
source "$(dirname "${BASH_SOURCE[0]}")/commun.sh" charge 9084

# grafana/k6:2.4.0
k6='grafana/k6@sha256:3d8e5c7f1d53ec59408c2ffbd9943602a0985ffcbd4a2430ec00f3ffca89796e'

pile_de_production
avec_essais
# La charge ralentit tout : avec dix secondes, c'est la date limite qui déciderait, et non le stock.
export PAYMENT_DELAY=PT1M

journal_contient() { compose logs --no-color postgres | LC_ALL=C grep -acF -- "$1" || true; }
etats() { sql "$1" "SELECT string_agg(n || ' ' || status, ', ' ORDER BY status) FROM (SELECT status, COUNT(*) AS n FROM $2 GROUP BY status) e"; }
verifier() { # description, attendu, obtenu
    [ "$2" = "$3" ] || echec "$1 : « $3 » et non « $2 »."
    echo "OK : $1 : $3"
}

# Une machine neuve n'a pas encore l'image.
docker image inspect "$k6" >/dev/null 2>&1 || docker pull --quiet "$k6" || echec 'l’image de k6 n’a pas pu être téléchargée.'

etape 'Une pile neuve, deux workers par service'
workers=(orders-worker stock-worker payment-worker payment-jobs notification-worker)
compose up -d --wait $(printf -- '--scale %s=2 ' "${workers[@]}")
deux_workers() { for worker in "${workers[@]}"; do verifier "$worker en marche" 2 "$(compose ps -q --status running "$worker" | wc -l | tr -d ' ')"; done; }
deux_workers
verifier 'boîtes en stock' 10 "$(sql stock "SELECT available FROM stock_item WHERE ref = 'BOITE'")"

etape 'Cinquante commandes au même moment'
docker run --rm -i --network "${COMPOSE_PROJECT_NAME}_default" -e "SITE=http://127.0.0.1:$ORDERS_PORT" "$k6" run --quiet - \
    <tests/charge/commandes.js >"$temporaire/k6" 2>&1 || { tail -n 8 "$temporaire/k6" >&2; echec 'k6 : un seuil est dépassé.'; }
tail -n 1 "$temporaire/k6"
parcours payer-lot 10 60
parcours calme 120

etape 'Le résultat'
# Dans les bases, et non d'après les réponses : une commande acceptée par la boutique peut rester sans suite.
verifier 'commandes' '10 confirmed, 40 refused' "$(etats orders orders)"
verifier 'réservations' '10 accepted, 40 refused' "$(etats stock reservation)"
verifier 'boîtes restantes' 0 "$(sql stock "SELECT available FROM stock_item WHERE ref = 'BOITE'")"
deux_workers
# Les journaux de Caddy : toutes les réponses, webhooks compris, et pas seulement celles que k6 a vues.
for site in orders payment bank; do
    compose logs --no-color --no-log-prefix "$site" >"$temporaire/$site"
    [ "$(LC_ALL=C grep -acE '"status":(200|202|204|303)' "$temporaire/$site")" -gt 0 ] || echec "aucune réponse dans le journal de $site."
    verifier "réponses 5xx de $site" 0 "$(LC_ALL=C grep -acE '"status":5[0-9][0-9]' "$temporaire/$site" || true)"
done
# D'abord la preuve qu'une erreur SQL se lit bien dans ce journal.
! sql orders 'SELECT 1/0' >/dev/null 2>&1 || echec 'la division par zéro devait échouer.'
verifier 'erreur témoin dans le journal de PostgreSQL' 1 "$(journal_contient 'division by zero')"
verifier 'interblocages' 0 "$(journal_contient 'deadlock detected')"
bilan_juste 50
etape 'La charge est passée'
