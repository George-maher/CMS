#!/bin/sh
# Production bootstrap for Laravel + Nginx + PHP-FPM.

set -e

# Production is determined from APP_ENV and from the foreground process.
PRODUCTION_MODE=0
if [ "${APP_ENV:-}" = "production" ]; then
    PRODUCTION_MODE=1
fi
if echo "$@" | grep -q "supervisord"; then
    PRODUCTION_MODE=1
fi

log_stage() {
    printf '[BOOT] %s\n' "$1"
}

fail_stage() {
    printf '[BOOT][ERROR] %s\n' "$1" >&2
    exit 1
}

# ═══════════════════════════════════════════════════════════════
# Supabase CA Certificate Provisioning (Railway + Supabase TLS)
# ═══════════════════════════════════════════════════════════════
# Reads DB_SSLROOTCERT_BASE64, decodes it, validates it is a PEM
# certificate, writes it atomically to /run/secrets/supabase-ca.crt,
# sets PGSSLROOTCERT for all subsequent processes, and enforces
# restrictive permissions. Never prints certificate contents or
# Base64 values.
#
# Railway variable: DB_SSLROOTCERT_BASE64 (base64-encoded PEM cert)
# Output:   /run/secrets/supabase-ca.crt (the decoded CA cert)
# Env:      PGSSLROOTCERT=/run/secrets/supabase-ca.crt
# ═══════════════════════════════════════════════════════════════

provision_supabase_ca_cert() {
    # Ensure /run/secrets directory exists (Docker secrets mount point;
    # may not exist in all container environments, e.g. bare Railway).
    mkdir -p /run/secrets

    local var_name="DB_SSLROOTCERT_BASE64"
    # POSIX-compatible replacement for indirect expansion ${!var_name}.
    # Only the permitted variable name is resolved; unknown names fall through
    # to the "unset" branch so provisioning is safely skipped.
    case "$var_name" in
        DB_SSLROOTCERT_BASE64)
            var_value=$(printf '%s' "${DB_SSLROOTCERT_BASE64}" 2>/dev/null)
            ;;
        *)
            var_value=""
            ;;
    esac

    # If the variable is unset or empty, nothing to do — let the operator
    # manage PGSSLROOTCERT manually if desired.
    if [ -z "$var_value" ]; then
        log_stage "DB_SSLROOTCERT_BASE64 is not set; skipping CA cert provisioning."
        return 0
    fi

    # Diagnostics: variable is set and provisioning will proceed
    log_stage "DB_SSLROOTCERT_BASE64 is set; proceeding with CA cert provisioning."

    log_stage "Provisioning Supabase CA certificate from DB_SSLROOTCERT_BASE64..."

    # --- Step 1: Strict Base64 decode ---
    # We decode withoutecho ing the value. Use a temp file to hold the
    # decoded binary so we can validate it before moving it into place.
    local decoded_tmp
    decoded_tmp=$(mktemp /tmp/supabase-ca-decode-XXXXXX)
    if [ -z "$decoded_tmp" ]; then
        fail_stage "Failed to create temporary file for Base64 decode."
    fi

    # Strict Base64 decode: reject characters outside the Base64 alphabet.
    # tr -d removes valid Base64 chars (+/=), anything remaining is invalid.
    local garbage
    garbage=$(printf '%s' "$var_value" | tr -d '+/' | tr -d '=' | grep -c '[^A-Za-z0-9]' || true)
    if [ "$garbage" -ne 0 ]; then
        rm -f "$decoded_tmp"
        fail_stage "DB_SSLROOTCERT_BASE64 contains invalid Base64 characters."
    fi

    # Diagnostics: input characteristics
    local encoded_len
    encoded_len=$(printf '%s' "$var_value" | wc -c)
    local has_whitespace
    has_whitespace=$(printf '%s' "$var_value" | grep -c '[[:space:]]' || true)
    if [ "$has_whitespace" -ne 0 ]; then
        log_stage "DB_SSLROOTCERT_BASE64 input contains whitespace."
    fi
    log_stage "DB_SSLROOTCERT_BASE64 encoded input byte length: $encoded_len"

    # Decode to the temp file; base64 -d may produce binary garbage.
    # shellcheck disable=SC2059
    if ! printf '%s' "$var_value" | base64 -d > "$decoded_tmp" 2>/dev/null; then
        rm -f "$decoded_tmp"
        fail_stage "Failed to decode DB_SSLROOTCERT_BASE64."
    fi

    # Diagnostics: decode result
    local decoded_len
    decoded_len=$(wc -c < "$decoded_tmp")
    log_stage "DB_SSLROOTCERT_BASE64 decoded byte length: $decoded_len"

    # --- Step 2a: Runtime diagnostics (execute even if PEM validation below fails) ---
    # These diagnostics run after successful Base64 decode but before PEM validation
    # that can exit the provisioning function via fail_stage.
    # Fixed: use grep -F -e for reliable fixed-string matching; handle empty variables.

    # SHA-256 hash of the decoded file bytes
    local decoded_sha256
    decoded_sha256=$(sha256sum "$decoded_tmp" 2>/dev/null | cut -d' ' -f1 || echo "sha256_unavailable")
    log_stage "DB_SSLROOTCERT_BASE64 SHA-256 hash of decoded bytes: $decoded_sha256"

    # Header found: true/false — use grep -F -e to avoid pattern misinterpretation
    local pem_header_found
    pem_header_found=$(grep -F -e '-----BEGIN CERTIFICATE-----' "$decoded_tmp" 2>/dev/null || true)
    # Default to 0 if grep produced empty output (e.g. no match or grep exit=1)
    : "${pem_header_found:=0}"
    if [ "$pem_header_found" -ge 1 ] 2>/dev/null; then
        log_stage "DB_SSLROOTCERT_BASE64 Header found: true"
    else
        log_stage "DB_SSLROOTCERT_BASE64 Header found: false"
    fi

    # Footer found: true/false — use grep -F -e for reliable fixed-string matching
    local pem_footer_found
    pem_footer_found=$(grep -F -e '-----END CERTIFICATE-----' "$decoded_tmp" 2>/dev/null || true)
    : "${pem_footer_found:=0}"
    if [ "$pem_footer_found" -ge 1 ] 2>/dev/null; then
        log_stage "DB_SSLROOTCERT_BASE64 Footer found: true"
    else
        log_stage "DB_SSLROOTCERT_BASE64 Footer found: false"
    fi

    # Certificate block count — fixed-string grep with explicit -e flag
    local pem_block_count
    pem_block_count=$(grep -F -c -e '-----BEGIN CERTIFICATE-----' "$decoded_tmp" 2>/dev/null || true)
    : "${pem_block_count:=0}"
    log_stage "DB_SSLROOTCERT_BASE64 Certificate block count: $pem_block_count"

    # First 4 decoded bytes in hexadecimal
    local first4_hex
    first4_hex=$(head -c 4 "$decoded_tmp" | od -A n -t x1 | tr -d ' \n' 2>/dev/null || echo "hex_unavailable")
    log_stage "DB_SSLROOTCERT_BASE64 First 4 decoded bytes in hex: $first4_hex"

    # --- Step 2: Validate that the decoded file is a PEM certificate ---
    # A valid PEM certificate starts with "-----BEGIN CERTIFICATE-----" 
    # (or "-----BEGIN PUBLIC KEY-----" for bare keys, but we want a CA cert).
    # Fixed: use grep -F -e for reliable fixed-string matching; avoid pattern
    # starting with ----- being interpreted as options.
    if ! grep -F -e '-----BEGIN CERTIFICATE-----' "$decoded_tmp" 2>/dev/null; then
        rm -f "$decoded_tmp"
        fail_stage "Decoded CA certificate is not a valid PEM certificate (missing 'BEGIN CERTIFICATE')."
    fi

    # Diagnostics: PEM header detection
    local pem_header_detected
    pem_header_detected=$(grep -F -c -e '-----BEGIN CERTIFICATE-----' "$decoded_tmp" 2>/dev/null || true)
    : "${pem_header_detected:=0}"
    if [ "$pem_header_detected" -ge 1 ] 2>/dev/null; then
        log_stage "Decoded CA certificate PEM header detected."
    else
        log_stage "Decoded CA certificate PEM header NOT detected."
    fi

    # Optional: verify the PEM has a matching END marker.
    if ! grep -F -e '-----END CERTIFICATE-----' "$decoded_tmp" 2>/dev/null; then
        rm -f "$decoded_tmp"
        fail_stage "Decoded CA certificate has no 'END CERTIFICATE' marker."
    fi

    # Diagnostics: PEM footer detection
    local pem_footer_detected
    pem_footer_detected=$(grep -F -c -e '-----END CERTIFICATE-----' "$decoded_tmp" 2>/dev/null || true)
    : "${pem_footer_detected:=0}"
    if [ "$pem_footer_detected" -ge 1 ]; then
        log_stage "Decoded CA certificate PEM footer detected."
    else
        log_stage "Decoded CA certificate PEM footer NOT detected."
    fi

    # Diagnostics: number of PEM certificate blocks
    local pem_block_count
    pem_block_count=$(grep -c '-----BEGIN CERTIFICATE-----' "$decoded_tmp" 2>/dev/null || true)
    log_stage "Decoded CA certificate PEM block count: $pem_block_count"

    # --- Step 3: Write atomically to /run/secrets/supabase-ca.crt ---
    local target_file="/run/secrets/supabase-ca.crt"
    local target_tmp
    target_tmp=$(mktemp /tmp/supabase-ca-target-XXXXXX)
    if [ -z "$target_tmp" ]; then
        rm -f "$decoded_tmp"
        fail_stage "Failed to create temporary file for target certificate."
    fi

    # Copy decoded content to target temp file, then mv for atomicity.
    cp "$decoded_tmp" "$target_tmp"

    # --- Step 4: Set restrictive permissions and ownership ---
    # Write root:root with mode 0600 so only root (the process starting
    # containers) can read it. The PGSSLROOTCERT path is read by libpq
    # running as www-data; we must ensure www-data can read it.
    #
    # Strategy: chmod 0640 root:root — owner root can read, group root
    # can read, others cannot. www-data is not in the root group, so we
    # also add acl or change ownership. However, Railway containers typically
    # run the app as www-data via setpriv. The simplest cross-platform approach
    # is to make the file readable by the group that the app runs as, or use
    # mode 0644 if the threat model allows it (the file contains only a PEM
    # CA public key, no private key or secret). We opt for 0640 with group
    # www-data so the app process can read it without root privileges.
    #
    # Actually, let's reconsider: the container entrypoint runs as root.
    # The php-fpm process runs as www-data (via setpriv in supervisord).
    # libpq needs to read the file. We'll set ownership to root:www-data
    # and mode 0640.
    chmod 0640 "$target_tmp"
    chown root:www-data "$target_tmp"

    # Atomic move into final position.
    mv "$target_tmp" "$target_file"

    # Ensure final permissions persist (mv preserves the mode of the
    # source file, but let's be explicit).
    chmod 0640 "$target_file"
    chown root:www-data "$target_file"

    # --- Step 5: Export PGSSLROOTCERT for all subsequent processes ---
    export PGSSLROOTCERT="/run/secrets/supabase-ca.crt"

    # Clean up the decode temp file.
    rm -f "$decoded_tmp"

    # Diagnostics: OpenSSL X.509 parsing and SHA-256 fingerprint
    if command -v openssl >/dev/null 2>&1; then
        if openssl x509 -in "$target_file" -noout 2>/dev/null; then
            log_stage "Decoded certificate passes OpenSSL X.509 parsing."
            local sha256_fingerprint
            sha256_fingerprint=$(openssl x509 -in "$target_file" -fingerprint -sha256 -noout 2>/dev/null)
            if [ -n "$sha256_fingerprint" ]; then
                log_stage "Decoded certificate SHA-256 fingerprint: $sha256_fingerprint"
            fi
        else
            log_stage "Decoded certificate FAILS OpenSSL X.509 parsing."
        fi
    else
        log_stage "openssl not available; skipping X.509 parsing diagnostics."
    fi

    log_stage "Supabase CA certificate provisioned: PGSSLROOTCERT=$PGSSLROOTCERT"
}

# Provision the CA certificate early, before any Laravel/PHP boot.
provision_supabase_ca_cert

log_stage "Preparing writable Laravel directories..."
mkdir -p /var/www/storage/framework/cache/data \
    /var/www/storage/framework/sessions \
    /var/www/storage/framework/views \
    /var/www/storage/logs \
    /var/www/bootstrap/cache

# Ownership can only be changed by root. When the container is started with a
# non-root `user:` the directories are expected to be writable already.
if [ "$(id -u)" = "0" ]; then
    chown -R www-data:www-data /var/www/storage /var/www/bootstrap/cache
    chmod -R 775 /var/www/storage /var/www/bootstrap/cache
fi

# Production configuration comes from Railway. Never create a development
# environment file in the production image.
if [ ! -f /var/www/.env ] && [ "$PRODUCTION_MODE" -eq 0 ]; then
    if [ -f /var/www/.env.docker ]; then
        log_stage "No .env found; using .env.docker for development."
        cp /var/www/.env.docker /var/www/.env
    elif [ -f /var/www/.env.example ]; then
        log_stage "No .env found; using .env.example for development."
        cp /var/www/.env.example /var/www/.env
    fi
fi

if [ "$PRODUCTION_MODE" -eq 1 ]; then
    log_stage "Validating production environment..."

    BLOCKERS=""
    if [ "${APP_ENV:-}" != "production" ]; then
        BLOCKERS="${BLOCKERS}\n  - APP_ENV must be exactly 'production'."
    fi

    case "${APP_DEBUG:-}" in
        false|FALSE|0) ;;
        *) BLOCKERS="${BLOCKERS}\n  - APP_DEBUG must be false." ;;
    esac

    if [ -z "${APP_KEY:-}" ] || ! APP_KEY="${APP_KEY:-}" php -r '
        $key = (string) getenv("APP_KEY");
        if (str_starts_with($key, "base64:")) {
            $decoded = base64_decode(substr($key, 7), true);
            exit(is_string($decoded) && strlen($decoded) === 32 ? 0 : 1);
        }
        exit(strlen($key) === 32 ? 0 : 1);
    '; then
        BLOCKERS="${BLOCKERS}\n  - APP_KEY must be a valid 32-byte Laravel key."
    fi

    DB_CONNECTION_VALUE="${DB_CONNECTION:-pgsql}"
    if [ "$DB_CONNECTION_VALUE" != "pgsql" ]; then
        BLOCKERS="${BLOCKERS}\n  - DB_CONNECTION must be pgsql."
    fi

    # TLS boundary: production must validate the server certificate and
    # hostname against the CA (Supabase Direct Connection). An unset value
    # would fall back to config/database.php's `require` default, which
    # encrypts the link but verifies neither the CA nor the hostname — fail
    # closed instead of silently downgrading to a local-development posture.
    # DB_SSLMODE comes from the hosting platform environment; it is never read
    # from the repository's backend/.env in production.
    if [ "${DB_SSLMODE:-}" != "verify-full" ]; then
        BLOCKERS="${BLOCKERS}\n  - DB_SSLMODE must be verify-full in production (TLS with CA and hostname validation)."
    fi

    # When verify-full SSL mode is enforced, the CA certificate must be
    # available for libpq to validate the server certificate and hostname.
    # This check must come after the DB_SSLMODE check so that an unverified
    # DB_SSLMODE does not bypass the PGSSLROOTCERT requirement.
    if [ "${DB_SSLMODE:-}" = "verify-full" ] && [ -z "${PGSSLROOTCERT:-}" ]; then
        BLOCKERS="${BLOCKERS}\n  - PGSSLROOTCERT must be set when DB_SSLMODE is verify-full."
    fi

    # When a CA bundle is declared it must be an actual readable file; an
    # unreadable PGSSLROOTCERT would make libpq fall back to ~/.postgresql or
    # fail later with a less actionable message.
    if [ -n "${PGSSLROOTCERT:-}" ] && [ ! -r "${PGSSLROOTCERT}" ]; then
        BLOCKERS="${BLOCKERS}\n  - PGSSLROOTCERT is set but the CA certificate file is not readable."
    fi

    # DATABASE_URL is sufficient. Otherwise require the explicit Laravel
    # PostgreSQL connection settings. Values are never printed.
    if [ -z "${DATABASE_URL:-}" ]; then
        if [ -z "${DB_HOST:-}" ] || \
           [ -z "${DB_DATABASE:-}" ] || \
           [ -z "${DB_USERNAME:-}" ] || \
           [ -z "${DB_PASSWORD:-}" ]; then
            BLOCKERS="${BLOCKERS}\n  - Configure DATABASE_URL or DB_HOST, DB_DATABASE, DB_USERNAME, and DB_PASSWORD."
        fi
    fi

    QUEUE_CONNECTION_VALUE="${QUEUE_CONNECTION:-database}"
    case "$QUEUE_CONNECTION_VALUE" in
        database|redis) ;;
        *) BLOCKERS="${BLOCKERS}\n  - QUEUE_CONNECTION must be database or redis." ;;
    esac
    export QUEUE_CONNECTION="$QUEUE_CONNECTION_VALUE"

    if [ -n "$BLOCKERS" ]; then
        printf '%b\n' "$BLOCKERS" >&2
        fail_stage "Production environment validation failed. No secrets were displayed."
    fi

    log_stage "Environment validation passed."
fi

# Rebuild generated caches using the current runtime environment.
rm -f /var/www/bootstrap/cache/config.php \
    /var/www/bootstrap/cache/packages.php \
    /var/www/bootstrap/cache/services.php

if [ "$PRODUCTION_MODE" -eq 1 ]; then
    log_stage "Waiting for PostgreSQL..."

    DB_MAX_ATTEMPTS="${DB_MAX_ATTEMPTS:-30}"
    DB_RETRY_DELAY_SECONDS="${DB_RETRY_DELAY_SECONDS:-2}"

    case "$DB_MAX_ATTEMPTS" in
        ''|*[!0-9]*|0) fail_stage "DB_MAX_ATTEMPTS must be a positive integer." ;;
    esac
    case "$DB_RETRY_DELAY_SECONDS" in
        ''|*[!0-9]*) fail_stage "DB_RETRY_DELAY_SECONDS must be a non-negative integer." ;;
    esac

    attempt=1
    database_ready=0
    while [ "$attempt" -le "$DB_MAX_ATTEMPTS" ]; do
        # Boot Laravel only for this connection probe. Suppress exception text
        # because database URLs may contain credentials. Output a sanitized
        # error category to stderr so operators can diagnose without secret
        # exposure. The category is written on the final attempt only.
        if php -d display_errors=0 -r '
            require "/var/www/vendor/autoload.php";
            $app = require "/var/www/bootstrap/app.php";
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            try {
                $app->make("db")->connection()->select("SELECT 1");
                exit(0);
            } catch (PDOException $e) {
                // Use PDO error code to categorize without exposing secrets.
                // PDO error codes are numeric; PostgreSQL server codes:
                //   08xxx = connection related, 28xxx = authorization, 53xxx = resources
                $code = $e->getCode();
                // Normalize to integer; SQLSTATE is 5 chars like 08001/28000/53000
                $sqlcode = is_int($code) ? $code : (is_string($code) ? intval($code) : 0);
                $sqlstate = $sqlcode ? sprintf('%05d', $sqlcode % 65536) : '00000';
                if ($sqlcode >= 8000 && $sqlcode <= 8999) {
                    fwrite(STDERR, "DB_CAT:connection:$sqlstate\n");
                } elseif ($sqlcode >= 28000 && $sqlcode <= 28999) {
                    fwrite(STDERR, "DB_CAT:authentication:$sqlstate\n");
                } elseif ($sqlcode >= 53000 && $sqlcode <= 53999) {
                    fwrite(STDERR, "DB_CAT:database_not_found:$sqlstate\n");
                } else {
                    fwrite(STDERR, "DB_CAT:connection_failure:$sqlstate\n");
                }
                exit(1);
            } catch (Throwable $e) {
                fwrite(STDERR, "DB_CAT:connection_failure:unknown\n");
                exit(1);
            }
        ' >/dev/null 2>/tmp/boot_err_${attempt}.txt; then
            # Probe failed; read the error category and SQLSTATE from the temp file
            if [ "$attempt" -eq "$DB_MAX_ATTEMPTS" ]; then
                if [ -f /tmp/boot_err_${attempt}.txt ] && grep -q '^DB_CAT:' /tmp/boot_err_${attempt}.txt; then
                    # Format: DB_CAT:category:sqlstate (category is the second colon-separated field)
                    db_cat=$(grep '^DB_CAT:' /tmp/boot_err_${attempt}.txt | head -1 | cut -d: -f2)
                else
                    db_cat="connection_failure"
                fi
                case "$db_cat" in
                    connection)
                        msg="Database connection failure: unable to resolve or connect to the PostgreSQL host. Check DB_HOST and network egress."
                        ;;
                    authentication)
                        msg="Database authentication failure: invalid username or password for the pooler. Check DB_USERNAME format (expected postgres.<project_ref> for Supabase pooler) and DB_PASSWORD."
                        ;;
                    database_not_found)
                        msg="Database not found: the specified DB_DATABASE does not exist on the server. Check DB_DATABASE value."
                        ;;
                    connection_failure)
                        msg="Database connection failure: unable to establish connection. Check DB_HOST, network egress, and TLS configuration."
                        ;;
                    *)
                        msg="Database connection failure: unknown error."
                        ;;
                esac
                printf '[BOOT] %s\n' "$msg" >&2
            fi
        else
            # Probe succeeded
            database_ready=1
            break
        fi

        if [ "$attempt" -lt "$DB_MAX_ATTEMPTS" ]; then
            sleep "$DB_RETRY_DELAY_SECONDS"
        fi
        attempt=$((attempt + 1))
    done

    # Clean up temp files
    rm -f /tmp/boot_err_*.txt

    if [ "$database_ready" -ne 1 ]; then
        fail_stage "$msg"
    fi

    log_stage "Database is reachable."
fi

if [ "${RUN_MIGRATIONS:-true}" = "true" ]; then
    log_stage "Running migrations..."
    if ! php /var/www/artisan migrate --force; then
        fail_stage "Laravel migrations failed. The container will not start with an unknown schema state."
    fi
    log_stage "Migrations completed."

    # Preserve the existing idempotent permission bootstrap.
    if [ "${RUN_PERMISSION_SEEDER:-true}" = "true" ]; then
        log_stage "Checking default role permissions..."
        permission_state=""
        if ! permission_state=$(php /var/www/artisan tinker --execute="\App\Models\Permission::clearCache(); echo \App\Models\Permission::getPermissionsForRole('admin') === [] ? 'missing' : 'seeded';" 2>/dev/null); then
            printf '%s\n' '[BOOT][WARN] Permission check failed; application startup will continue for operator review.' >&2
        else
            case "$permission_state" in
                *missing*)
                    if ! php /var/www/artisan db:seed --class=PermissionSeeder --force; then
                        printf '%s\n' '[BOOT][WARN] Permission seeder failed; application startup will continue for operator review.' >&2
                    else
                        log_stage "Permission seeder completed."
                    fi
                    ;;
                *seeded*) log_stage "Default role permissions are present." ;;
                *) printf '%s\n' '[BOOT][WARN] Permission check returned an unexpected result; application startup will continue for operator review.' >&2 ;;
            esac
        fi
    fi
else
    log_stage "Migrations disabled for this service (RUN_MIGRATIONS=${RUN_MIGRATIONS:-unset})."
fi

# Nginx serves public storage through its alias and Laravel has a safe fallback
# route. A symlink failure is therefore reported but is not a boot blocker.
#
# A link whose target is unreachable still satisfies `-L`, which is exactly how
# a link created inside the container against a bind-mounted tree becomes
# permanently broken on the host (for example a Windows junction pointing at
# /var/www/storage/app/public). `-e` follows the link, so test that instead and
# rebuild with --force: a stale entry shadows both the nginx alias and the
# Laravel /storage fallback, which makes every stored image 404.
if [ ! -e /var/www/public/storage ]; then
    if ! php /var/www/artisan storage:link --force >/dev/null 2>&1; then
        printf '%s\n' '[BOOT][WARN] Storage symlink could not be created; public storage will use the configured fallback.' >&2
    fi
fi

if [ "$PRODUCTION_MODE" -eq 1 ]; then
    # Default CORS/FRONTEND origins so a forgotten Railway variable never
    # silently breaks cross-origin access. Operators can still override.
    if [ -z "${CORS_ALLOWED_ORIGINS:-}" ]; then
        if [ -n "${FRONTEND_URL:-}" ]; then
            export CORS_ALLOWED_ORIGINS="${FRONTEND_URL}"
        else
            export CORS_ALLOWED_ORIGINS="https://cms-flame-eta.vercel.app"
            export FRONTEND_URL="https://cms-flame-eta.vercel.app"
        fi
        printf '%s\n' '[BOOT][WARN] CORS_ALLOWED_ORIGINS was unset; defaulted to '"${CORS_ALLOWED_ORIGINS}"'.' >&2
    fi
    if [ -z "${FRONTEND_URL:-}" ]; then
        export FRONTEND_URL="${CORS_ALLOWED_ORIGINS%%,*}"
        printf '%s\n' '[BOOT][WARN] FRONTEND_URL was unset; defaulted to '"${FRONTEND_URL}"'.' >&2
    fi

    log_stage "Configuring Nginx for Railway PORT ${PORT:-8080}..."

    PORT="${PORT:-8080}"
    case "$PORT" in
        ''|*[!0-9]*) fail_stage "PORT must be a valid TCP port number." ;;
    esac
    if [ "$PORT" -lt 1 ] || [ "$PORT" -gt 65535 ]; then
        fail_stage "PORT must be between 1 and 65535."
    fi

    sed -i "s/listen 8080;/listen ${PORT};/g" /etc/nginx/conf.d/default.conf

    log_stage "Building Laravel config cache..."
    if ! php /var/www/artisan config:cache; then
        fail_stage "Laravel config cache failed."
    fi

    log_stage "Building Laravel route cache..."
    if ! php /var/www/artisan route:cache; then
        fail_stage "Laravel route cache failed."
    fi

    log_stage "Building Laravel view cache..."
    if ! php /var/www/artisan view:cache; then
        fail_stage "Laravel view cache failed."
    fi

    log_stage "Laravel caches completed."
fi

if [ "$#" -eq 0 ]; then
    fail_stage "No foreground process was supplied; refusing to start an empty container."
fi

# ---------------------------------------------------------------------------
# Storage ownership after the root boot phase
# ---------------------------------------------------------------------------
# Every artisan command above (migrate, tinker, db:seed, storage:link,
# config:cache, ...) runs as root and therefore leaves root-owned files in the
# shared storage volume: cache entries under storage/framework/cache/data and
# storage/logs/laravel.log.
#
# PHP-FPM serves requests as www-data. A request whose file-cache key hashes to
# a root-owned directory (or any request that needs to log an exception) then
# fails with "Failed to open stream: Permission denied". The handler cannot log
# that failure either, so Laravel returns an empty 500 with no entry in
# laravel.log — which is exactly how this bug hid itself.
#
# Re-asserting ownership after the last root PHP process removes that landmine.
if [ "$(id -u)" = "0" ]; then
    chown -R www-data:www-data /var/www/storage /var/www/bootstrap/cache
    chmod -R 775 /var/www/storage /var/www/bootstrap/cache
fi

# Long-running artisan processes (queue worker, scheduler) write to the same
# storage volume while they run. Starting them as root would recreate the
# root-owned cache/log files that break PHP-FPM, so drop privileges first.
# setpriv is used instead of su because it preserves the container environment
# (DB_*, APP_KEY, ...) and needs no shell quoting.
if [ "$(id -u)" = "0" ] && [ "${1:-}" = "php" ] && [ "${2:-}" = "artisan" ]; then
    log_stage "Starting artisan process as www-data..."
    exec setpriv --reuid=www-data --regid=www-data --init-groups -- "$@"
fi

log_stage "Starting Supervisor..."
exec "$@"
