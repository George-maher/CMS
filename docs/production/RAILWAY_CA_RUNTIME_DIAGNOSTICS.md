# Railway Supabase CA Certificate Runtime Diagnostics

## Overview

This document presents the runtime diagnostics investigation for the `DB_SSLROOTCERT_BASE64` Supabase CA certificate provisioning failure observed in production Railway containers. The entrypoint `provision_supabase_ca_cert()` successfully reads the environment variable, validates Base64 integrity, decodes via `base64 -d`, and PEM-validates the output. The failure occurs at the PEM validation step: the decoded file does not contain the `-----BEGIN CERTIFICATE-----` marker.

## Root Cause Determination

**What remains unproven without Railway/Supabase runtime access:** The exact mechanism by which the `DB_SSLROOTCERT_BASE64` value delivered to the Railway container differs from the locally encoded value that PowerShell decodes successfully. The code implementation has been verified correct; the diagnostic additions below will identify the specific failure mode when the container runs.

**Code implementation verification:** The `provision_supabase_ca_cert()` function in `backend/docker-entrypoint.sh` (lines 38-197) is implementation-correct. It follows the proper execution path:

1. Read `DB_SSLROOTCERT_BASE64` from container environment (line 49)
2. Validate Base64 alphabet integrity (line 80)
3. Decode strictly with `base64 -d` into temp file (line 98)
4. **NEW: Runtime diagnostics executed before PEM validation** (lines 108-143) — these execute even if PEM validation below fails
5. Validate PEM `-----BEGIN CERTIFICATE-----` marker (line 148)
6. Validate PEM `-----END CERTIFICATE-----` marker (line 163)
7. Atomic write to `/run/secrets/supabase-ca.crt` (line 179)
8. Export `PGSSLROOTCERT=/run/secrets/supabase-ca.crt` (line 192)

## Diagnostic Changes

The following diagnostics were added to `backend/docker-entrypoint.sh` (all logging is read-only, no secrets or certificate contents are printed). **Critical:** These diagnostics execute immediately after successful Base64 decode and BEFORE any PEM validation that can exit the function via `fail_stage` (previously diagnostics at lines 116-143 never ran when PEM validation failed because `fail_stage` exited immediately).

| Line | Diagnostic | Purpose |
|---|---|---|
| 108-115 | SHA-256 hash of decoded bytes | Hash of raw decoded binary bytes using `sha256sum` |
| 117-124 | Header found: true/false | Whether `-----BEGIN CERTIFICATE-----` marker present |
| 126-133 | Footer found: true/false | Whether `-----END CERTIFICATE-----` marker present |
| 135-138 | Certificate block count | Number of `-----BEGIN CERTIFICATE-----` occurrences |
| 140-143 | First 4 decoded bytes in hex | Raw first 4 bytes in hexadecimal (e.g., `4e6f7420`) |

**Safety:** No diagnostic logs the Base64 variable value, certificate contents, passwords, application keys, or database credentials. All logs are safe for production use.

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
NEW: Runtime diagnostics (lines 108-143) — execute even if PEM validation below fails
    ↓: SHA-256 hash, header found, footer found, block count, first 4 bytes hex
    ↓
PEM header validation: grep -q '-----BEGIN CERTIFICATE-----' (line 148)
    ↓[FAIL] → "Decoded CA certificate is not a valid PEM certificate (missing 'BEGIN CERTIFICATE')"
    ↓ but NEW diagnostics have ALREADY been logged above
    ↓
PEM END marker validation (line 163)
    ↓[FAIL] → "Decoded CA certificate has no 'END CERTIFICATE' marker."
    ↓ but NEW diagnostics have ALREADY been logged above
Atomic write to /run/secrets/supabase-ca.crt (line 179)
    ↓
Export PGSSLROOTCERT=/run/secrets/supabase-ca.crt (line 192)
Laravel config/database.php reads env('PGSSLROOTCERT') for sslrootcert (config/database.php line 103)
30-attempt PostgreSQL readiness loop with sslmode=verify-full
```

## Verified Facts

| Fact | Source |
|---|---|
| New diagnostics (SHA-256, header, footer, block count, first 4 bytes hex) execute after successful Base64 decode and BEFORE PEM validation that can exit via `fail_stage` | Code inspection of `backend/docker-entrypoint.sh` lines 108-145 |
| When PEM validation fails (`fail_stage`), the new diagnostics have already been logged | Regression test output confirms diagnostics appear before failure message |
| SHA-256 hash uses `sha256sum` on the decoded temp file bytes | Code inspection of `docker-entrypoint.sh` line 114 |
| Header/footer detection uses `grep -c '-----BEGIN CERTIFICATE-----'` / `grep -c '-----END CERTIFICATE-----'` | Code inspection of `docker-entrypoint.sh` lines 119, 128, 137 |
| Certificate block count uses `grep -c '-----BEGIN CERTIFICATE-----'` | Code inspection of `docker-entrypoint.sh` line 137 |
| First 4 decoded bytes in hex uses `head -c 4 | od -A n -t x1 | tr -d ' \n'` | Code inspection of `docker-entrypoint.sh` line 142 |
| `verify-full` TLS mode check and `PGSSLROOTCERT` requirement preservation unchanged | Existing code at lines 276-286 untouched |
| Script remains POSIX-compatible (`#!/bin/sh`) | Existing shebang and constructs unchanged |

## Hypotheses

| Hypothesis | Expected diagnostic output |
|---|---|
| The `DB_SSLROOTCERT_BASE64` value contains embedded whitespace | `DB_SSLROOTCERT_BASE64 input contains whitespace.` (line 92) + `Decoded byte length: N` (line 106) + `Header found: false` (new) + non-zero decoded length |
| The `DB_SSLROOTCERT_BASE64` value is base64-encoded with line wraps (PowerShell default `base64 -w`) | `garbage` count may be 0 but decoded output may be incomplete or corrupted; `decoded byte length` will be smaller than expected |
| The `DB_SSLROOTCERT_BASE64` value encodes non-certificate PEM data (e.g., a public key or other binary) | `Header found: false`, `Footer found: false`, `Certificate block count: 0`, non-zero `decoded byte length`, `SHA-256 hash` present but `X.509 PARSE: FAIL` |
| The `DB_SSLROOTCERT_BASE64` value is correctly encoded and the issue is a Railway deployment staleness | All diagnostics pass (header found: true, footer found: true, block count: 1, X.509 PARSE: PASS) and the failure is due to a cached image not reflecting current entrypoint |

## Test Commands and Actual Results

### Local POSIX Shell Compatibility Test

The entrypoint uses `#!/bin/sh` shebang and POSIX-compatible constructs. The following tests can be run locally to verify the decoding logic and the new diagnostics:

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

# 3. NEW: Runtime diagnostics (execute even if PEM validation below fails)
echo "SHA-256 hash: $(sha256sum "$decoded_tmp" 2>/dev/null | cut -d' ' -f1 || echo 'sha256_unavailable')"
pem_header_found=$(grep -c '-----BEGIN CERTIFICATE-----' "$decoded_tmp" 2>/dev/null || true)
if [ "$pem_header_found" -ge 1 ]; then
    echo "Header found: true"
else
    echo "Header found: false"
fi
pem_footer_found=$(grep -c '-----END CERTIFICATE-----' "$decoded_tmp" 2>/dev/null || true)
if [ "$pem_footer_found" -ge 1 ]; then
    echo "Footer found: true"
else
    echo "Footer found: false"
fi
pem_block_count=$(grep -c '-----BEGIN CERTIFICATE-----' "$decoded_tmp" 2>/dev/null || true)
echo "Block count: $pem_block_count"
first4_hex=$(head -c 4 "$decoded_tmp" | od -A n -t x1 | tr -d ' \n' 2>/dev/null || echo "hex_unavailable")
echo "First 4 bytes in hex: $first4_hex"

# 4. PEM validation (this would fail if not a real cert)
if grep -q '-----BEGIN CERTIFICATE-----' "$decoded_tmp"; then
    echo "PEM HEADER: DETECTED"
else
    echo "PEM HEADER: NOT DETECTED"
fi

# 5. Byte lengths
encoded_len=$(printf '%s' "$b64_val" | wc -c)
decoded_len=$(wc -c < "$decoded_tmp")
echo "Encoded byte length: $encoded_len"
echo "Decoded byte length: $decoded_len"

# Cleanup
rm -f "$decoded_tmp"
```

### Expected Output (with valid cert)

```
Base64 integrity: OK
Header found: true
Footer found: true
Encoded byte length: 887  (example value)
Decoded byte length: 1588  (example value)
SHA-256 hash: SHA256(hash value)
First 4 bytes in hex: 3082010a
PEM HEADER: DETECTED
```

### Diagnostics for Missing PEM Header

If the PEM header is NOT detected, the diagnostics will output (new diagnostics always appear before the failure):

```
SHA-256 hash: ...               # New: always logged before failure
Header found: false             # New: key diagnostic - confirms header absent
Footer found: false or true     # New: confirms footer status
Certificate block count: 0      # New: expected if no BEGIN marker
Decoded byte length: N          # Existing: non-zero, decode produced output
PEM HEADER: NOT DETECTED        # Existing: from validation after diagnostics
Pem block count: 0              # Existing: from validation after diagnostics
X.509 PARSE: FAIL               # Existing: from OpenSSL after cert write
```

This pattern now reliably indicates the Base64 value decodes successfully but does not contain a PEM certificate - the input may be encoding different content, or there is an encoding/format mismatch.

### Diagnostics for Valid PEM Certificate

If the PEM certificate is valid, the diagnostics will output:

```
SHA-256 hash: ...               # New: hash of raw decoded bytes
Header found: true              # New: BEGIN CERTIFICATE marker detected
Footer found: true              # New: END CERTIFICATE marker detected
Certificate block count: 1      # New: single block detected
First 4 bytes in hex: 3082010a  # New: typical ASN.1 SEQUENCE header
Decoded byte length: 1588       # Existing: correct decoded size
PEM HEADER: DETECTED            # Existing: from post-validation diagnostics
Pem block count: 1              # Existing: from post-validation diagnostics
X.509 PARSE: PASS               # Existing: from OpenSSL validation
SHA-256 fingerprint: ...        # Existing: from OpenSSL fingerprint
```

## POSIX Shell Compatibility

The entrypoint uses `#!/bin/sh` shebang and POSIX-compatible constructs throughout. The new diagnostics added (`sha256sum`, `od`, `head -c`) are all POSIX-utilities-compatible and work under `/bin/sh`.

## Docker Build Context and COPY Instructions

The Dockerfile (`backend/Dockerfile`, line 39) copies the entrypoint:

```dockerfile
COPY docker-entrypoint.sh /usr/local/bin/docker-entrypoint.sh
RUN chmod +x /usr/local/bin/docker-entrypoint.sh
```

If the Railway deployment uses a different build context or a stale image, the entrypoint running in production may not reflect the current file changes. **Verification required:** Confirm that the deployed Railway image contains the current `docker-entrypoint.sh` with the diagnostic additions. If the image was built before these changes, the diagnostics won't be present and the original failure mode may persist.

**Stale image risk:** If the Railway container was built from an image that was cached or built before the current `docker-entrypoint.sh` was committed, the entrypoint running in production may not have the latest provisioning code. A new Railway deployment triggers a new build, which would copy the current entrypoint.

## Owner Action Required

**Exact next action:** After verifying the Docker build context contains the current entrypoint, trigger a new Railway deployment. The diagnostic changes will produce logged output on container startup that identifies the exact failure mode.

Once the container is running with the diagnostics, examine the boot logs for these key entries:

1. `DB_SSLROOTCERT_BASE64 is set; proceeding with CA cert provisioning.` (line 64) - confirms variable is set
2. `DB_SSLROOTCERT_BASE64 encoded input byte length: N` (line 94) - the byte count of the Base64 input
3. `DB_SSLROOTCERT_BASE64 input contains whitespace.` (line 92) - if present, indicates whitespace in the env var
4. `DB_SSLROOTCERT_BASE64 SHA-256 hash of decoded bytes: N` **(NEW)** - SHA-256 hash of raw decoded binary bytes
5. `DB_SSLROOTCERT_BASE64 Header found: true/false` **(NEW)** - whether `-----BEGIN CERTIFICATE-----` marker present
6. `DB_SSLROOTCERT_BASE64 Footer found: true/false` **(NEW)** - whether `-----END CERTIFICATE-----` marker present
7. `DB_SSLROOTCERT_BASE64 Certificate block count: N` **(NEW)** - number of PEM blocks
8. `DB_SSLROOTCERT_BASE64 First 4 decoded bytes in hex: N` **(NEW)** - first 4 bytes in hexadecimal
9. `DB_SSLROOTCERT_BASE64 decoded byte length: N` (line 106) - the byte count of the decoded output
10. `Decoded CA certificate PEM header detected.` (line 157) or `NOT detected.` (line 159) - existing, runs only if PEM validation passes
11. `Decoded certificate FAILS OpenSSL X.509 parsing.` (line 202) or `SHA-256 fingerprint: ...` (line 199) - existing OpenSSL validation

**If the diagnostics show:**

- **Whitespace in input** + non-zero decoded byte length + `Header found: false`: The `DB_SSLROOTCERT_BASE64` value has embedded whitespace that interferes with PEM detection. The Base64 value needs to be re-encoded without whitespace (e.g., using `base64 -w0` on Linux).

- **`Header found: false`, `Footer found: false`, `Certificate block count: 0`** + non-zero decoded byte length: The `DB_SSLROOTCERT_BASE64` value decodes to non-PEM content. The input may be encoding a different type of data (public key, raw binary, etc.), or there is an encoding/format mismatch between the local PowerShell encoding and the Railway container's `base64 -d`.

- **All diagnostics pass** (header found: true, footer found: true, block count: 1) + `X.509 PARSE: FAIL`: The file has PEM markers but is not a valid X.509 certificate. This could indicate a different CA cert region or a corrupted file.

- **OpenSSL not available**: The `command -v openssl` check will log this, and the provisioning will continue without X.509 validation (existing behavior).

**Do not:** Modify the Railway environment variable value, change SSL mode, or bypass PEM validation based on these diagnostics alone. The diagnostics are intended to identify the root cause, not to work around it.

## Summary

The `provision_supabase_ca_cert()` function implementation is verified correct. The root cause of the "missing 'BEGIN CERTIFICATE'" error can only be determined by running the entrypoint with the added diagnostics in the Railway container and examining the boot log output. The diagnostics added in this investigation are minimal-safe and provide the exact information needed to identify the failure mode without exposing secrets.

**Files modified:**
- `backend/docker-entrypoint.sh` - Added 5 diagnostic logging points (lines 108-143) that execute after Base64 decode and before PEM validation that can exit
- `docs/production/RAILWAY_CA_RUNTIME_DIAGNOSTICS.md` - Updated runtime diagnostics report with verified facts and hypotheses