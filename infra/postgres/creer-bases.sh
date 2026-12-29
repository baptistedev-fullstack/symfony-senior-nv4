#!/bin/bash
# Lancé par l'image PostgreSQL à la création du volume : une base et un compte par service.
set -euo pipefail

# Le mot de passe passe par une variable de psql, qui l'échappe.
sql() {
    psql --quiet --set ON_ERROR_STOP=1 --username "$POSTGRES_USER" --dbname postgres "$@"
}

for service in orders stock payment notification; do
    variable="${service^^}_DB_PASSWORD"
    sql --set name="$service" --set password="${!variable:?$variable est obligatoire}" <<'SQL'
CREATE ROLE :"name" LOGIN PASSWORD :'password';
CREATE DATABASE :"name" OWNER :"name";
-- Par défaut, tout compte peut ouvrir toute base.
REVOKE ALL ON DATABASE :"name" FROM PUBLIC;
SQL
done

sql --command 'REVOKE ALL ON DATABASE postgres, template1 FROM PUBLIC'

# Le compte des essais d'ensemble et les bases de test n'existent que si ce mot de passe est donné : jamais par défaut en production.
# Ce compte lit les quatre bases, pour le bilan, et n'écrit dans aucune.
if [ -n "${ESSAIS_DB_PASSWORD:-}" ]; then
    sql --set password="$ESSAIS_DB_PASSWORD" <<'SQL'
CREATE ROLE essais LOGIN PASSWORD :'password';
GRANT CONNECT ON DATABASE orders, stock, payment, notification TO essais;
-- Lire toutes les tables, celles que les migrations créeront comprises.
GRANT pg_read_all_data TO essais;
SQL
    # PostgreSQL laisse tout compte connecté créer un « grand objet ». Aucun service ne s'en sert.
    for service in orders stock payment notification; do
        sql --dbname "$service" --command 'REVOKE EXECUTE ON FUNCTION lo_create(oid), lo_creat(integer), lo_from_bytea(oid, bytea) FROM PUBLIC'
    done

    # Les tests d'un service ont leur propre base : son compte n'a pas le droit d'en créer.
    for service in orders stock payment notification; do
        sql --set name="$service" --set test="${service}_test" <<'SQL'
CREATE DATABASE :"test" OWNER :"name";
REVOKE ALL ON DATABASE :"test" FROM PUBLIC;
SQL
    done
fi
