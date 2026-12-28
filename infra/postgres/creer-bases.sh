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

# Le compte des essais d'ensemble n'existe que si son mot de passe est donné : jamais par défaut en production.
if [ -n "${ESSAIS_DB_PASSWORD:-}" ]; then
    sql --set password="$ESSAIS_DB_PASSWORD" <<'SQL'
CREATE ROLE essais LOGIN PASSWORD :'password';
SQL
fi
