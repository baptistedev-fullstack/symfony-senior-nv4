#!/usr/bin/env bash
# Usage : bash tests/verifier-hasard.sh [graine]
# Soixante commandes payées, refusées, tardives ou annulées, pendant que chaque conteneur est tué au moins une fois, à des
# moments tirés au hasard ; PostgreSQL est arrêté une fois, proprement. La même graine redonne les mêmes choix (App\Hazard).
# Un échec garde les journaux et les coupures dans un dossier, nommé avec la graine. Environ quatre minutes.
graine="${1:-$((RANDOM * 32768 + RANDOM))}"
[[ "$graine" =~ ^[0-9]{1,9}$ ]] || { echo 'Usage : bash tests/verifier-hasard.sh [graine], un nombre de neuf chiffres au plus.' >&2; exit 64; }
source "$(dirname "${BASH_SOURCE[0]}")/commun.sh" hasard 8984
echo "Graine : $graine"

pile_de_production
avec_essais

# Avant le ménage, qui efface la pile et ses journaux.
garder() {
    local code=$? dossier="${JOURNAUX:-${TMPDIR:-/tmp}/senior-nv4-journaux}/hasard-$graine"
    [ -z "${joueur:-}" ] || kill "$joueur" 2>/dev/null || true
    if [ "$code" -ne 0 ]; then
        mkdir -p "$dossier"
        docker compose --profile '*' logs --no-color --timestamps >"$dossier/conteneurs.log" 2>&1 || true
        cp "$temporaire/coupures" "$temporaire/joueur" "$temporaire/faites" "$dossier/" 2>/dev/null || true
        echo "Graine $graine : journaux gardés dans $dossier. Pour rejouer : bash tests/verifier-hasard.sh $graine" >&2
    fi
    menage "$code"
}
trap garder EXIT

etape 'Une pile neuve'
parcours coupures "$graine" >"$temporaire/coupures"
prevues="$(wc -l <"$temporaire/coupures" | tr -d ' ')"
[ "$prevues" -ge 15 ] || echec "$prevues coupures tirées seulement."
compose up -d --wait

etape "Soixante commandes pendant $prevues coupures"
parcours hasard "$graine" >"$temporaire/joueur" 2>&1 &
joueur=$!
couper_conteneur() { docker "$geste" "$conteneur" >/dev/null 2>&1; }
faites=0
: >"$temporaire/faites"
while read -r geste service avant pendant <&3; do
    sleep "$avant"
    # Un worker qui vient de perdre la base ou RabbitMQ peut être en train de redémarrer.
    attendre 60 "$service en marche" en_marche "$service"
    conteneur="$(compose ps -q "$service")"
    # Un worker qui s'arrête de lui-même juste avant n'est pas une coupure : elle est refaite.
    attendre 60 "$service à couper" couper_conteneur
    [ "$(docker inspect --format '{{.State.Running}}' "$conteneur")" = false ] || echec "$service tourne encore après « $geste »."
    sortie="$(docker inspect --format '{{.State.ExitCode}}' "$conteneur")"
    [ "$geste" != kill ] || [ "$sortie" = 137 ] || echec "$service est sorti avec le code $sortie : il n'a pas été tué."
    echo "$(date -u +%H:%M:%S) $geste $service, $pendant s" | tee -a "$temporaire/faites"
    sleep "$pendant"
    # Pour Docker, « kill » est un arrêt voulu : « restart: unless-stopped » ne rallume rien.
    docker start "$conteneur" >/dev/null
    faites=$((faites + 1))
done 3<"$temporaire/coupures"
[ "$faites" = "$prevues" ] || echec "$faites coupures faites sur $prevues."

etape 'Les clients finissent, puis tout doit retomber juste'
code=0
wait "$joueur" || code=$?
joueur=
cat "$temporaire/joueur"
[ "$code" = 0 ] || echec "les clients n'ont pas pu finir, code $code."
parcours calme 300
bilan_juste 60
for etat in confirmed refused cancelled; do
    [ "$(sql orders "SELECT COUNT(*) > 0 FROM orders WHERE status = '$etat'")" = t ] || echec "aucune commande « $etat » : le tirage n'a pas tout essayé."
done
rembourses="$(sql payment "SELECT COUNT(*) FROM payment WHERE refund = 'done'")"
[ "$rembourses" -gt 0 ] || echec 'aucun remboursement.'
etape "Graine $graine : $faites coupures, $rembourses remboursements, tout est juste"
