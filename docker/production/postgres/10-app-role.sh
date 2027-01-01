#!/bin/sh
# Runs once, when the database is created. The application gets its own account without administrator
# rights, so an error in the application cannot switch off the protection of the financial history.
set -eu

psql -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d postgres \
    -v app="$APP_DB_USER" -v password="$APP_DB_PASSWORD" -v name="$APP_DB_NAME" <<'SQL'
CREATE ROLE :"app" LOGIN PASSWORD :'password' NOSUPERUSER NOCREATEDB NOCREATEROLE;
CREATE DATABASE :"name" OWNER :"app";
REVOKE ALL ON DATABASE :"name" FROM PUBLIC;
SQL
