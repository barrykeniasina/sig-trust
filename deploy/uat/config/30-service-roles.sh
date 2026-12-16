#!/bin/bash
# Runs once, when the database is made: one login for each service, limited to its own data.
set -euo pipefail
role() {  # login, password, database, schema
  psql -v ON_ERROR_STOP=1 -U postgres -d "$3" -v login="$1" -v password="$2" -v db="$3" -v schema="$4" <<'SQL'
CREATE ROLE :"login" LOGIN PASSWORD :'password';
REVOKE ALL ON DATABASE :"db" FROM PUBLIC;
GRANT CONNECT ON DATABASE :"db" TO :"login";
GRANT USAGE ON SCHEMA :"schema" TO :"login";
GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA :"schema" TO :"login";
GRANT USAGE, SELECT, UPDATE ON ALL SEQUENCES IN SCHEMA :"schema" TO :"login";
SQL
}
role sig_certify "$CERTIFY_DB_PASSWORD" inji_certify certify
role sig_verify "$VERIFY_DB_PASSWORD" inji_verify verify
