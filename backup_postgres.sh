#!/bin/sh
# Phase 11 — PostgreSQL logical backup (POSIX / Linux / Git-Bash hosts).
#
# Windows hosts should use scripts/backup_postgres.ps1, which mirrors this
# script's behaviour (same format, naming, metadata and integrity checks).
#
# Guarantees:
#   * custom format (-Fc)
#   * never overwrites an existing backup (timestamped name + noclobber check)
#   * no password in argv (runs as the postgres OS user over the local socket,
#     which pg_hba.conf trusts for local connections)
#   * records sha256 + pg_restore TOC next to the dump
#   * restrictive file mode (600)
#   * retention is opt-in via PRUNE=1; default is a dry-run report
#
# Usage:
#   sh backup_postgres.sh                 # create a backup
#   PRUNE=1 sh backup_postgres.sh         # also delete backups older than RETENTION_DAYS
set -eu

DATABASE="${DATABASE:-church_management}"
CONTAINER="${CONTAINER:-church_postgres}"
BACKUP_DIR="${BACKUP_DIR:-$(CDPATH= cd -- "$(dirname -- "$0")" && pwd)/backups}"
RETENTION_DAYS="${RETENTION_DAYS:-30}"
PRUNE="${PRUNE:-0}"

STAMP="$(date -u +%Y%m%dT%H%M%SZ)"
FILE_NAME="${DATABASE}_${STAMP}.dump"
TARGET="${BACKUP_DIR}/${FILE_NAME}"
REMOTE_TMP="/tmp/${FILE_NAME}"

if ! docker inspect -f '{{.State.Running}}' "$CONTAINER" 2>/dev/null | grep -q true; then
    echo "[backup] container $CONTAINER is not running" >&2
    exit 1
fi

mkdir -p "$BACKUP_DIR"
chmod 700 "$BACKUP_DIR"

if [ -e "$TARGET" ]; then
    echo "[backup] refusing to overwrite existing backup: $TARGET" >&2
    exit 1
fi

echo "[backup] dumping ${DATABASE} from ${CONTAINER} -> ${TARGET}"
# No password: local socket as the postgres OS user.
docker exec -u postgres "$CONTAINER" pg_dump -Fc -Z 9 --no-owner --no-acl -d "$DATABASE" -f "$REMOTE_TMP"
docker cp "${CONTAINER}:${REMOTE_TMP}" "$TARGET"
docker exec -u root "$CONTAINER" rm -f "$REMOTE_TMP"

SIZE="$(wc -c < "$TARGET" | tr -d ' ')"
if [ "$SIZE" -lt 1024 ]; then
    echo "[backup] backup too small (${SIZE} bytes); deleting" >&2
    rm -f "$TARGET"
    exit 1
fi

# Integrity: the archive must be readable by pg_restore --list.
docker cp "$TARGET" "${CONTAINER}:${REMOTE_TMP}"
docker exec -u postgres "$CONTAINER" pg_restore --list "$REMOTE_TMP" > "${TARGET%.dump}.toc.txt"
docker exec -u root "$CONTAINER" rm -f "$REMOTE_TMP"

SHA="$(sha256sum "$TARGET" | awk '{print $1}')"
chmod 600 "$TARGET" "${TARGET%.dump}.toc.txt"

{
    printf 'file=%s\n' "$FILE_NAME"
    printf 'database=%s\n' "$DATABASE"
    printf 'container=%s\n' "$CONTAINER"
    printf 'bytes=%s\n' "$SIZE"
    printf 'sha256=%s\n' "$SHA"
    printf 'created_utc=%s\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)"
    printf 'encrypted=false\n'
    printf 'retention_days=%s\n' "$RETENTION_DAYS"
} > "${TARGET%.dump}.meta.txt"
chmod 600 "${TARGET%.dump}.meta.txt"

echo "[backup] OK ${TARGET} bytes=${SIZE} sha256=${SHA}"

# Retention: dry-run unless PRUNE=1.
OLD="$(find "$BACKUP_DIR" -maxdepth 1 -name "${DATABASE}_*.dump" -type f -mtime "+${RETENTION_DAYS}" 2>/dev/null || true)"
if [ -z "$OLD" ]; then
    echo "[backup] retention: nothing older than ${RETENTION_DAYS} days"
elif [ "$PRUNE" != "1" ]; then
    echo "[backup] retention dry-run (set PRUNE=1 to delete):"
    printf '%s\n' "$OLD"
else
    printf '%s\n' "$OLD" | while IFS= read -r f; do
        [ -n "$f" ] || continue
        echo "[backup] deleting ${f}"
        rm -f "$f" "${f%.dump}.toc.txt" "${f%.dump}.meta.txt"
    done
fi
