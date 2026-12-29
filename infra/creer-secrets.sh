#!/usr/bin/env bash
# Écrit un fichier de secrets neufs pour compose.prod.yaml, sans les afficher :
#   bash infra/creer-secrets.sh            écrit .env.local, à la racine du dépôt, que git ignore ;
#   bash infra/creer-secrets.sh <fichier>  écrit ailleurs.
# Un fichier existant n'est jamais écrasé : les bases et RabbitMQ gardent les mots de passe de leur premier démarrage.
set -euo pipefail

fichier="${1:-$(cd "$(dirname "$0")/.." && pwd)/.env.local}"

# Hexadécimal : rien qui couperait une adresse, ni que Compose interpréterait.
tirer() { openssl rand -hex "$1"; }

contenu=''
ajouter() { # nom, valeur
    [ -n "$2" ] || { echo "Aucune valeur tirée pour $1 : openssl est-il là ?" >&2; exit 1; }
    contenu+="$1=$2"$'\n'
}
for nom in ORDERS STOCK PAYMENT NOTIFICATION BANK; do
    ajouter "${nom}_APP_SECRET" "$(tirer 32)"
done
for nom in ORDERS STOCK PAYMENT NOTIFICATION; do
    ajouter "${nom}_DB_PASSWORD" "$(tirer 24)"
    ajouter "${nom}_AMQP_PASSWORD" "$(tirer 24)"
done
ajouter POSTGRES_PASSWORD "$(tirer 24)"
ajouter BANK_API_TOKEN "$(tirer 32)"
# La forme de Standard Webhooks : « whsec_ » puis 32 octets en base64.
octets="$(openssl rand -base64 32)"
ajouter BANK_WEBHOOK_SECRET "${octets:+whsec_$octets}"

# « noclobber » refuse d'ouvrir un fichier qui existe, et « umask » le crée illisible aux autres comptes dès la première
# seconde : ni l'un ni l'autre ne laisse de moment où le fichier serait lisible ou remplacé.
umask 077
set -o noclobber
if ! { : > "$fichier"; } 2>/dev/null; then
    echo "Impossible de créer $fichier : il existe déjà, ou son dossier n'est pas accessible. Rien n'est écrit." >&2
    exit 1
fi
printf '%s' "$contenu" >> "$fichier"

echo "Secrets écrits dans $fichier. Pour démarrer :"
echo "  docker compose -f compose.prod.yaml --env-file $fichier up -d --wait"
