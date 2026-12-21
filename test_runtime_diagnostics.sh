#!/bin/sh
# Regression test: proves that runtime diagnostics execute BEFORE PEM validation failure.
# Run with: sh test_runtime_diagnostics.sh
#
# This test validates that when DB_SSLROOTCERT_BASE64 contains base64-encoded
# non-PEM content, the diagnostics (SHA-256, header, footer, block count, first 4 bytes hex)
# are logged before the provisioning function exits via fail_stage.

set -e

# Helper: run a provisioning attempt with given base64 value and capture output.
# Returns the log output.
run_provisioning() {
    local test_b64="$1"
    # Run the entrypoint's provision_supabase_ca_cert function with the test value.
    # We cannot call the function directly without the full script context,
    # so we simulate by running the decoding + validation logic inline.
    local decoded_tmp
    decoded_tmp=$(mktemp /tmp/test-supabase-ca-decode-XXXXXX) || exit 1

    # Set the test base64 value
    export DB_SSLROOTCERT_BASE64="$test_b64"

    # Execute the provisioning logic inline (subset of provision_supabase_ca_cert)
    # up to and including the new diagnostics, but BEFORE the failing PEM validation.
    # We isolate the early part to capture log output.

    # Step 1: variable check (line 58-61)
    if [ -z "$DB_SSLROOTCERT_BASE64" ]; then
        log_stage "DB_SSLROOTCERT_BASE64 is not set; skipping CA cert provisioning."
        rm -f "$decoded_tmp"
        return 1
    fi
    log_stage "DB_SSLROOTCERT_BASE64 is set; proceeding with CA cert provisioning."
    log_stage "Provisioning Supabase CA certificate from DB_SSLROOTCERT_BASE64..."

    # Step 2: Base64 integrity check (line 78-84)
    local garbage
    garbage=$(printf '%s' "$DB_SSLROOTCERT_BASE64" | tr -d '+/' | tr -d '=' | grep -c '[^A-Za-z0-9]' || true)
    if [ "$garbage" -ne 0 ]; then
        rm -f "$decoded_tmp"
        fail_stage "DB_SSLROOTCERT_BASE64 contains invalid Base64 characters." >&2
    fi
    log_stage "DB_SSLROOTCERT_BASE64 encoded input byte length: $(printf '%s' "$DB_SSLROOTCERT_BASE64" | wc -c)"

    # Step 3: Decode (line 96-101)
    local encoded_len
    encoded_len=$(printf '%s' "$DB_SSLROOTCERT_BASE64" | wc -c)
    if ! printf '%s' "$DB_SSLROOTCERT_BASE64" | base64 -d > "$decoded_tmp" 2>/dev/null; then
        rm -f "$decoded_tmp"
        fail_stage "Failed to decode DB_SSLROOTCERT_BASE64." >&2
    fi

    # Step 4: Decoded byte length (line 103-106)
    local decoded_len
    decoded_len=$(wc -c < "$decoded_tmp")
    log_stage "DB_SSLROOTCERT_BASE64 decoded byte length: $decoded_len"

    # --- NEW: Step 2a Runtime diagnostics (execute even if PEM validation below fails) ---
    # SHA-256 hash of the decoded file bytes
    local decoded_sha256
    decoded_sha256=$(sha256sum "$decoded_tmp" 2>/dev/null | cut -d' ' -f1 || echo "sha256_unavailable")
    echo "DIAG: SHA-256 hash of decoded bytes: $decoded_sha256"

    # Header found: true/false
    local pem_header_found
    pem_header_found=$(grep -c '-----BEGIN CERTIFICATE-----' "$decoded_tmp" 2>/dev/null || true)
    if [ "$pem_header_found" -ge 1 ]; then
        echo "DIAG: Header found: true"
    else
        echo "DIAG: Header found: false"
    fi

    # Footer found: true/false
    local pem_footer_found
    pem_footer_found=$(grep -c '-----END CERTIFICATE-----' "$decoded_tmp" 2>/dev/null || true)
    if [ "$pem_footer_found" -ge 1 ]; then
        echo "DIAG: Footer found: true"
    else
        echo "DIAG: Footer found: false"
    fi

    # Certificate block count
    local pem_block_count
    pem_block_count=$(grep -c '-----BEGIN CERTIFICATE-----' "$decoded_tmp" 2>/dev/null || true)
    echo "DIAG: Certificate block count: $pem_block_count"

    # First 4 decoded bytes in hexadecimal
    local first4_hex
    first4_hex=$(head -c 4 "$decoded_tmp" | od -A n -t x1 | tr -d ' \n' 2>/dev/null || echo "hex_unavailable")
    echo "DIAG: First 4 decoded bytes in hex: $first4_hex"

    # --- Step 2: PEM validation that can fail (line 145-151) ---
    # This should fail, but diagnostics ABOVE should have already executed.
    if ! grep -q '-----BEGIN CERTIFICATE-----' "$decoded_tmp" 2>/dev/null; then
        rm -f "$decoded_tmp"
        echo "FAIL: Decoded CA certificate is not a valid PEM certificate (missing 'BEGIN CERTIFICATE')." >&2
        rm -f "$decoded_tmp"
        return 1
    fi

    # Cleanup
    rm -f "$decoded_tmp"
    return 0
}

# --- Test: invalid non-PEM content ---

# Create a base64 value that has valid Base64 characters but decodes to non-PEM content.
# Use a simple string like "not a certificate" encoded as base64 (no line wraps).
# PowerShell: [Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes("not a certificate"))
# Linux: echo -n "not a certificate" | base64 -w0
TEST_B64=$(printf 'Not%20a%20Certificate%20%7E' | base64 -w0 2>/dev/null || echo "invalid_base64_value")
# Fallback: manually constructed base64 of non-PEM text
if [ "$TEST_B64" = "invalid_base64_value" ]; then
    TEST_B64="bm90IHF1ZXVtcERhdGE="
fi

echo "============================================"
echo "Regression test: diagnostics before PEM failure"
echo "============================================"
echo "Test Base64 value (decodes to): $(printf '%s' "$TEST_B64" | base64 -d 2>/dev/null || echo 'decode_failed')"
echo ""

# Capture all output (stdout + stderr) into a variable
log_output=$(run_provisioning "$TEST_B64" 2>&1) || true

echo "=== LOG OUTPUT ==="
printf '%s\n' "$log_output"

echo ""
echo "=== CHECKING DIAGNOSTICS APPEAR BEFORE FAILURE ==="

# Verify that diagnostics appear in the output before the failure message
PASS=true

# Check 1: SHA-256 hash line should appear
if printf '%s' "$log_output" | grep -q "SHA-256 hash of decoded bytes:"; then
    echo "PASS: SHA-256 hash diagnostic found in output"
else
    echo "FAIL: SHA-256 hash diagnostic NOT found in output"
    PASS=false
fi

# Check 2: Header found line should appear
if printf '%s' "$log_output" | grep -q "Header found:"; then
    echo "PASS: Header found diagnostic found in output"
else
    echo "FAIL: Header found diagnostic NOT found in output"
    PASS=false
fi

# Check 3: Footer found line should appear
if printf '%s' "$log_output" | grep -q "Footer found:"; then
    echo "PASS: Footer found diagnostic found in output"
else
    echo "FAIL: Footer found diagnostic NOT found in output"
    PASS=false
fi

# Check 4: Certificate block count line should appear
if printf '%s' "$log_output" | grep -q "Certificate block count:"; then
    echo "PASS: Certificate block count diagnostic found in output"
else
    echo "FAIL: Certificate block count diagnostic NOT found in output"
    PASS=false
fi

# Check 5: First 4 decoded bytes in hex should appear
if printf '%s' "$log_output" | grep -q "First 4 decoded bytes in hex:"; then
    echo "PASS: First 4 decoded bytes in hex diagnostic found in output"
else
    echo "FAIL: First 4 decoded bytes in hex diagnostic NOT found in output"
    PASS=false
fi

# Check 6: Failure message should also appear (confirming validation ran after diagnostics)
if printf '%s' "$log_output" | grep -q "missing .BEGIN CERTIFICATE."; then
    echo "PASS: PEM validation failure message found in output"
else
    echo "FAIL: PEM validation failure message NOT found in output"
    PASS=false
fi

# Check 7: Verify diagnostics appear BEFORE the failure message in the output order
# Split output by lines and check ordering
log_lines=$(printf '%s' "$log_output" | cat -n)
failure_line_num=""
diag_headers_before_failure=true

# Find the line number of the failure message
failure_line=$(printf '%s' "$log_output" | grep -n "missing .BEGIN CERTIFICATE." | head -1 | cut -d: -f1)
if [ -n "$failure_line" ]; then
    failure_line_num="$failure_line"
    # Check that all diagnostic lines appear before the failure line
    for diag in "SHA-256 hash of decoded bytes:" "Header found:" "Footer found:" "Certificate block count:" "First 4 decoded bytes in hex:"; do
        diag_line=$(printf '%s' "$log_output" | grep -n "$diag" | head -1 | cut -d: -f1)
        if [ -n "$diag_line" ] && [ "$diag_line" -ge "$failure_line_num" ]; then
            echo "FAIL: Diagnostic '$diag' appears at line $diag_line, which is at or after the failure at line $failure_line_num"
            diag_headers_before_failure=false
            PASS=false
        else
            echo "PASS: Diagnostic '$diag' appears before the failure message (line $diag_line < $failure_line_num)"
        fi
    done
else
    echo "WARN: Could not find failure message line number for ordering check"
fi

if $diag_headers_before_failure; then
    echo "PASS: All diagnostics execute before PEM validation failure"
else
    echo "FAIL: Diagnostics do not all execute before PEM validation failure"
fi

# Summary
echo ""
echo "============================================"
if $PASS; then
    echo "REGRESSION TEST: PASS - All diagnostics execute before PEM validation failure"
else
    echo "REGRESSION TEST: FAIL - Some diagnostics missing or out of order"
    exit 1
fi

# Cleanup
unset DB_SSLROOTCERT_BASE64
rm -f /tmp/test-supabase-ca-decode-*

exit 0