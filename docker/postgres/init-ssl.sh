#!/bin/sh
# Phase 11 — enable PostgreSQL server-side TLS on a freshly initialised data
# directory. Runs once from /docker-entrypoint-initdb.d during initdb.
#
# The server certificate and private key are supplied read-only at
# /run/pg-tls (a host directory or Docker secret mount). They are copied into
# $PGDATA/ssl so the postgres server can enforce 0600 ownership on the key
# regardless of the host mount's permission model.
set -eu

SRC=/run/pg-tls
if [ ! -f "$SRC/server.crt" ] || [ ! -f "$SRC/server.key" ]; then
    echo "[init-ssl] ERROR: $SRC/server.crt and $SRC/server.key are required" >&2
    exit 1
fi

mkdir -p "$PGDATA/ssl"
cp "$SRC/server.crt" "$PGDATA/ssl/server.crt"
cp "$SRC/server.key" "$PGDATA/ssl/server.key"
chmod 644 "$PGDATA/ssl/server.crt"
chmod 600 "$PGDATA/ssl/server.key"

cat >> "$PGDATA/postgresql.conf" <<'EOF'

# Phase 11 — TLS enforced for all client connections.
ssl = on
ssl_cert_file = 'ssl/server.crt'
ssl_key_file = 'ssl/server.key'
ssl_min_protocol_version = 'TLSv1.2'
EOF

# Require TLS for every non-loopback TCP connection. PostgreSQL evaluates
# pg_hba.conf top-down, so the default `host ... scram-sha-256` rule must be
# converted to `hostssl` rather than merely adding a new rule after it.
if grep -qE '^host[[:space:]]+all[[:space:]]+all[[:space:]]+all[[:space:]]+scram-sha-256' "$PGDATA/pg_hba.conf"; then
    sed -i -E 's/^host([[:space:]]+all[[:space:]]+all[[:space:]]+all[[:space:]]+scram-sha-256)/hostssl\1/' "$PGDATA/pg_hba.conf"
fi

echo "[init-ssl] TLS enabled (server.crt installed, key mode 0600, hostssl enforced)."
