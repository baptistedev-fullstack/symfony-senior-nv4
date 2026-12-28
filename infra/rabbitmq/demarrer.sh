#!/bin/sh
# Écrit les définitions de RabbitMQ avec l'empreinte des mots de passe, puis démarre le serveur.
# Le fichier final reste dans le conteneur : le dépôt ne contient que des modèles, sans empreinte.
set -eu

definitions=/etc/rabbitmq/definitions
mkdir -p "$definitions"
rm -f "$definitions"/*.json

# Format attendu par RabbitMQ : base64(sel + SHA-256(sel + mot de passe)), avec un sel de 4 octets.
password_hash() {
    salt="$(od -An -N4 -tx1 /dev/urandom | tr -d ' \n')"
    digest="$({ printf '%s' "$salt" | xxd -r -p; printf '%s' "$1"; } | sha256sum | cut -d ' ' -f 1)"
    printf '%s%s' "$salt" "$digest" | xxd -r -p | base64 | tr -d '\n'
}

cp /infra/definitions.template.json "$definitions/10-services.json"
for service in ORDERS STOCK PAYMENT NOTIFICATION; do
    password="$(printenv "${service}_AMQP_PASSWORD" || true)"
    if [ -z "$password" ]; then
        echo "${service}_AMQP_PASSWORD est obligatoire." >&2
        exit 1
    fi
    sed -i "s|@${service}_PASSWORD_HASH@|$(password_hash "$password")|" "$definitions/10-services.json"
done

# Le compte de supervision des essais n'existe que si son mot de passe est donné : jamais par défaut en production.
if [ -n "${ESSAIS_AMQP_PASSWORD:-}" ]; then
    sed "s|@ESSAIS_PASSWORD_HASH@|$(password_hash "$ESSAIS_AMQP_PASSWORD")|" /infra/essais.template.json > "$definitions/20-essais.json"
fi

chown -R rabbitmq:rabbitmq "$definitions"
chmod 700 "$definitions"
cp /infra/rabbitmq.conf /etc/rabbitmq/conf.d/90-senior-nv4.conf

exec docker-entrypoint.sh rabbitmq-server
