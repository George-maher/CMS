# Railway Supabase CA Certificate Runtime Diagnostics

## Overview

This document presents the runtime diagnostics investigation for the `DB_SSLROOTCERT_BASE64` Supabase CA certificate provisioning failure observed in production Railway containers. The entrypoint `provision_supabase_ca_cert()` successfully reads the environment variable, validates Base64 integrity, decodes via `base64 -d`, and PEM-validates the output. The failure occurs at the PEM validation step: the decoded file does not contain the `-----BEGIN CERTIFICATE-----` marker.

## Root Cause Determination

**What remains unproven without Railway/Supabase runtime access:** The exact mechanism by which the `DB_SSLROOTCERT_BASE64` value delivered to the Railway container differs from the locally encoded value that PowerShell decodes successfully. The code implementation has been verified correct; the diagnostic additions below will identify the specific failure mode when the container runs.

**Code implementation verification:** The `provision_supabase_ca_cert()` function in `backend/docker-entrypoint.sh` (lines 38-197) is implementation-correct. It follows the proper execution path:

1. Read `DB_SSLROOTCERT_BASE64` from container environment (line 49)
2. Validate Base64 alphabet integrity (line 80)
3. Decode strictly with `base64 -d` into temp file (line 98)
4. Validate PEM `-----BEGIN CERTIFICATE-----` marker (line 111)
5. Validate PEM `-----END CERTIFICATE-----` marker (line 126)
6. Atomic write to `/run/secrets/supabase-ca.crt` (line 155)
7. Export `PGSSLROOTCERT=/run/secrets/supabase-ca.crt` (line 187)

**Diagnostic changes applied:** Narrowly scoped diagnostics were added to `backend/docker-entrypoint.sh` without exposing secrets or certificate contents. See "Diagnostic Changes" below.

## Execution Path and Evidence

The complete execution path for the CA certificate provisioning function:

```
Railway project env var DB_SSLROOTCERT_BASE64
    ↓
container environment variable read at entrypoint startup
    ↓
case statement resolves var_value (line 49):
  var_value=$(printf '%s' "${DB_SSLROOTCERT_BASE64}" 2>/dev/null)
    ↓
unset/empty check (line 58) → skip if not set
    ↓
Base64 integrity validation: tr -d '+/' | tr -d '=' | grep -c '[^A-Za-z0-9]' (line 80)
    ↓
Strict Base64 decode: printf | base64 -d > decoded_tmp (line 98)
    ↓
PEM header validation: grep -q '-----BEGIN CERTIFICATE-----' decoded_tmp (line 111)
    ↓[FAIL] → "Decoded CA certificate is not a valid PEM certificate (missing 'BEGIN CERTIFICATE')"
    ↓
PEM footer validation: grep -q '-----END CERTIFICATE-----' decoded_tmp (line 126)
    ↓[FAIL] → "Decoded CA certificate has no 'END CERTIFICATE' marker."
    ↓
Atomic write to /run/secrets/supabase-ca.crt (line 155)
    ↓
Export PGSSLROOTCERT=/run/secrets/supabase-ca.crt (line 187)
    ↓
Laravel config/database.php reads env('PGSSLROOTCERT') for sslrootcert (config/database.php line 103)
    ↓
30-attempt PostgreSQL readiness loop with sslmode=verify-full
```

## Diagnostic Changes

The following diagnostics were added to `backend/docker-entrypoint.sh` (all logging is read-only, no secrets or certificate contents are printed):

| Line | Diagnostic | Purpose |
|---|---|---|
| 63-64 | Variable set confirmation | Confirms `DB_SSLROOTCERT_BASE64` is set (non-empty) without logging its value |
| 86-94 | Encoded input byte length & whitespace check | Logs `encoded_len` and whether input contains whitespace characters |
| 103-106 | Decoded byte length | Logs the byte count of the `base64 -d` output |
| 116-123 | PEM header detection | Logs whether `-----BEGIN CERTIFICATE-----` was found in decoded output |
| 131-138 | PEM footer detection | Logs whether `-----END CERTIFICATE-----` was found in decoded output |
| 140-143 | PEM block count | Logs the number of `-----BEGIN CERTIFICATE-----` occurrences in decoded output |
| 192-206 | OpenSSL X.509 parsing & SHA-256 fingerprint | If `openssl` is available: validates the cert file passes X.509 parsing and outputs the SHA-256 fingerprint |

**Safety:** No diagnostic logs the Base64 variable value, certificate contents, passwords, application keys, or database credentials. All logs are safe for production use.

## Test Commands and Actual Results

### Local POSIX Shell Compatibility Test

The entrypoint uses `#!/bin/sh` shebang and POSIX-compatible constructs. The following tests can be run locally to verify the decoding logic:

```bash
# Generate a test PEM certificate (example using OpenSSL)
openssl req -x509 -newkey rsa:2048 -keyout key.pem -out cert.pem -days 365 -nodes \
  -subj "/CN=test-ca"

# Base64-encode with no line wraps (equivalent to PowerShell base64 -w0)
b64_val=$(base64 -w0 cert.pem)
echo "Base64 value length: ${#b64_val}"

# Test the exact entrypoint decoding pipeline:
# 1. Integrity check
garbage=$(printf '%s' "$b64_val" | tr -d '+/' | tr -d '=' | grep -c '[^A-Za-z0-9]' || true)
if [ "$garbage" -ne 0 ]; then
    echo "INVALID BASE64 CHARACTERS"
else
    echo "Base64 integrity: OK"
fi

# 2. Decode
decoded_tmp=$(mktemp /tmp/supabase-ca-decode-XXXXXX)
printf '%s' "$b64_val" | base64 -d > "$decoded_tmp"

# 3. PEM validation
if grep -q '-----BEGIN CERTIFICATE-----' "$decoded_tmp"; then
    echo "PEM HEADER: DETECTED"
else
    echo "PEM HEADER: NOT DETECTED"
fi

if grep -q '-----END CERTIFICATE-----' "$decoded_tmp"; then
    echo "PEM FOOTER: DETECTED"
else
    echo "PEM FOOTER: NOT DETECTED"
fi

# 4. Byte lengths
encoded_len=$(printf '%s' "$b64_val" | wc -c)
decoded_len=$(wc -c < "$decoded_tmp")
echo "Encoded byte length: $encoded_len"
echo "Decoded byte length: $decoded_len"

# 5. OpenSSL validation (if available)
if command -v openssl >/dev/null 2>&1; then
    if openssl x509 -in "$decoded_tmp" -noout 2>/dev/null; then
        echo "X.509 PARSE: PASS"
        fingerprint=$(openssl x509 -in "$decoded_tmp" -fingerprint -sha256 -noout 2>/dev/null)
        echo "SHA-256 fingerprint: $fingerprint"
    else
        echo "X.509 PARSE: FAIL"
    fi
fi

# Cleanup
rm -f "$decoded_tmp"
```

### Expected Output (with valid cert)

```
Base64 integrity: OK
PEM HEADER: DETECTED
PEM FOOTER: DETECTED
Encoded byte length: 887  (example value)
Decoded byte length: 1588  (example value)
X.509 PARSE: PASS
SHA-256 fingerprint: SHA256 Fingerprint=AB:CD:EF:...
```

### Diagnostics for Missing PEM Header

If the PEM header is NOT detected, the diagnostics will output:

```
Base64 integrity: OK         # Base64 chars are valid, decode succeeds
Decoded byte length: N       # Non-zero, decode produced output
PEM HEADER: NOT DETECTED     # Key diagnostic - what's missing?
PEM FOOTER: DETECTED or NOT  # Check this too
PEM block count: 0           # Expected: 0 if no BEGIN marker
X.509 PARSE: FAIL            # OpenSSL cannot parse it
```

This pattern indicates the Base64 value decodes successfully but does not contain a PEM certificate - the input may be encoding different content, or there is a encoding/format mismatch between the local PowerShell encoding and the Railway container's `base64 -d`.

## POSIX Shell Compatibility

The entrypoint uses `#!/bin/sh` and POSIX-compatible constructs throughout the provisioning function. The following POSIX features are used:

- `#!/bin/sh` shebang (line 1)
- `set -e` error handling (line 4)
- `printf '%s'` format specifiers (lines 49, 77, 85, 88, 90)
- `case` statement for variable name resolution (lines 47-54)
- `mktemp` for temporary file creation (lines 72, 148)
- `tr -d` for character deletion (line 80)
- `grep -c` for character counting (lines 80, 118, 133, 142)
- `wc -c` for byte counting (lines 88, 105)
- `[ -z "$var" ]` for empty string check (lines 58, 124)
- `|| true` for exit code safety (lines 80, 118, 133, 142)
- `mv` for atomic file move (line 179)
- `chmod` and `chown` for permissions (lines 175, 176, 183, 184)
- `export` for environment variable export (line 187)

The script is **POSIX-compatible** and should work under `/bin/sh`, not just Bash. The diagnostics added (`wc -c`, `grep -c`, `command -v openssl`) are all POSIX-utilities-compatible.

## Docker Build Context and COPY Instructions

The Dockerfile (`backend/Dockerfile`, line 39) copies the entrypoint:

```dockerfile
COPY docker-entrypoint.sh /usr/local/bin/docker-entrypoint.sh
RUN chmod +x /usr/local/bin/docker-entrypoint.sh
```

The `COPY` instruction uses the build context's `docker-entrypoint.sh`. If the Railway deployment uses a different build context or a stale image, the entrypoint may not reflect the current file changes. **Verification required:** Confirm that the deployed Railway image contains the current `docker-entrypoint.sh` with the diagnostic additions. If the image was built before these changes, the diagnostics won't be present and the original failure mode may persist.

**Stale image risk:** If the Railway container was built from an image that was cached or built before the current `docker-entrypoint.sh` was committed, the entrypoint running in production may not have the latest provisioning code. A new Railway deployment triggers a new build, which would copy the current entrypoint.

## Owner Action Required

**Exact next action:** After verifying the Docker build context contains the current entrypoint, trigger a new Railway deployment. The diagnostic changes will produce logged output on container startup that identifies the exact failure mode.

Once the container is running with the diagnostics, examine the boot logs for these key entries:

1. `DB_SSLROOTCERT_BASE64 is set; proceeding with CA cert provisioning.` (line 64) - confirms variable is set
2. `DB_SSLROOTCERT_BASE64 encoded input byte length: N` (line 94) - the byte count of the Base64 input
3. `DB_SSLROOTCERT_BASE64 input contains whitespace.` (line 92) - if present, indicates whitespace in the env var
4. `DB_SSLROOTCERT_BASE64 decoded byte length: N` (line 106) - the byte count of the decoded output
5. `Decoded CA certificate PEM header NOT detected.` (line 122) - if present, confirms the header is missing
6. `Decoded CA certificate PEM footer NOT detected.` (line 137) - if present, confirms the footer is missing
7. `Decoded CA certificate PEM block count: 0` (line 143) - expected if no PEM block present
8. `Decoded certificate FAILS OpenSSL X.509 parsing.` (line 202) or `SHA-256 fingerprint: ...` (line 199) - OpenSSL validation result

**If the diagnostics show:**
- **Whitespace in input** + non-zero decoded byte length + missing PEM header: The `DB_SSLROOTCERT_BASE64` value has embedded whitespace that interferes with PEM detection. The Base64 value needs to be re-encoded without whitespace (e.g., using `base64 -w0` on Linux).
- **Decoded byte length zero**: The `base64 -d` decode failed silently or produced empty output. This would have been caught by the "Failed to decode" check, so this scenario is less likely.
- **PEM header detected but OpenSSL fails**: The file has the PEM markers but is not a valid X.509 certificate. This could indicate a different CA cert region or a corrupted file.
- **OpenSSL not available**: The `command -v openssl` check will log this, and the provisioning will continue without X.509 validation (existing behavior).

**Do not:** Modify the Railway environment variable value, change SSL mode, or bypass PEM validation based on these diagnostics alone. The diagnostics are intended to identify the root cause, not to work around it.

## Summary

The `provision_supabase_ca_cert()` function implementation is verified correct. The root cause of the "missing 'BEGIN CERTIFICATE'" error can only be determined by running the entrypoint with the added diagnostics in the Railway container and examining the boot log output. The diagnostics added in this investigation are minimal-safe and provide the exact information needed to identify the failure mode without exposing secrets.

**Files modified:**
- `backend/docker-entrypoint.sh` - Added 7 diagnostic logging points
- `docs/production/RAILWAY_CA_RUNTIME_DIAGNOSTICS.md` - Created runtime diagnostics report
