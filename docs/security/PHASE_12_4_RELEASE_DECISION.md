# Phase 12.4 — Release Decision

## GO / CONDITIONAL GO / NO-GO Assessment

This document records the release decision for the Supabase Direct Connection architecture adaptation.

### GO — All Required Production Controls Are Verified

**Conditions that must be met for GO**:

- [ ] Supabase project credentials obtained (hostname, database name, service role password)
- [ ] Supabase CA certificate mounted read-only in production container at `PGSSLROOTCERT` path
- [ ] `DB_SSLMODE=verify-full` configured in `backend/.env` for production environment
- [ ] Dedicated least-privilege database role `church_app` created in Supabase (not using `postgres`)
- [ ] IPv6 connectivity verified in production hosting environment
- [ ] Backup and restore plan documented and tested (`docs/deployment/SUPABASE_FREE_PLAN_LIMITATIONS.md`)
- [ ] TLS verification passed: `ssl=true` from `pg_stat_ssl` query
- [ ] Plaintext connections fail with `sslmode=verify-full`
- [ ] CA certificate validation confirmed (invalid CA causes failure)
- [ ] Hostname mismatch causes failure
- [ ] Database role model implemented with least-privilege grants
- [ ] Church tenant isolation remains enforced by `BelongsToChurch` + `ChurchScope`
- [ ] Full PHPUnit suite passes (local Docker PostgreSQL regression tests)
- [ ] PHPStan level-max: 0 errors
- [ ] Pint: 0 issues
- [ ] Frontend build: 0 ESLint errors
- [ ] Frontend TypeScript: 0 errors
- [ ] Playwright authentication smoke tests pass
- [ ] Tenant isolation and role authorization tests pass

If all the above are independently verified, the release decision is **GO**.

### CONDITIONAL GO — Architecture Is Prepared, But Noncritical Integrations Remain

**Conditions for CONDITIONAL GO**:

- [ ] Supabase connection configuration is prepared (environment variables, database.php TLS settings)
- [ ] CA certificate is not yet mounted or hostname not yet verified
- [ ] Backup plan documented but not yet tested
- [ ] IPv6 compatibility not yet verified in production environment
- [ ] Some noncritical integrations (e.g., Supabase Storage upload flow) remain on local file storage
- [ ] Role grants have been defined but not yet applied to the Supabase project

If the Supabase database connection itself is verified and working, but some noncritical integrations remain pending, the release decision is **CONDITIONAL GO**. The system can connect to Supabase for core database operations, but some features may still use local storage or have limited functionality.

### NO-GO — Database Connection Security, Environment Separation, or Data Protection Are Unresolved

**Conditions that result in NO-GO**:

- [ ] Supabase credentials are unavailable — runtime verification BLOCKED
- [ ] `PGSSLROOTCERT` path is not mounted — production container cannot establish TLS
- [ ] `DB_SSLMODE=verify-full` causes connection failures that cannot be resolved
- [ ] IPv6 is unavailable and Direct Connection is required (no acceptable alternative)
- [ ] Backup and restore plan is not documented — Free Plan has no automatic backups
- [ ] TLS verification cannot produce `ssl=true` — connection security unresolved
- [ ] Database role grants cannot be applied without risking data loss or tenant isolation breach
- [ ] Plaintext connections do not fail when `sslmode=verify-full` is set — security boundary broken
- [ ] `sslmode=verify-full` cannot validate the CA certificate — TLS architecture flawed
- [ ] Church tenant isolation cannot be enforced on the Supabase connection

If any of the above unresolved blockers exist, the release decision is **NO-GO**. Do not deploy. Do not commit or push. Do not claim the CMS is production-ready until the actual Supabase connection and recovery strategy have been verified.

### Decision Framework

```
+--------------------------+
|  All verification PASSED?|
+------------+-------------+
|     YES    |     GO      |
+------------+-------------+
|            |
v            v
+------------+-------------+
|  Some checks   | CONDITIONAL GO|
|  pending but   |               |
|  core connection|               |
|  verified      |               |
+------------+-------------+
|            |
v            v
+------------+-------------+
|  Critical      |   NO-GO       |
|  blockers      |               |
|  unresolved    |               |
+------------+-------------+
```

### Verification Must Use the Actual Test Environment

- Never report production regression tests as passing if the production container does not contain the test suite.
- Use the actual test environment (`phpunit.postgres.xml` with `church_management_test` database) for regression testing.
- If Supabase credentials are unavailable, distinguish local regression PASS from Supabase integration BLOCKED.

### Final Statement

> **Do not equate successful local Docker tests with successful Supabase production integration.**
>
> **Do not deploy.**
>
> **Do not commit or push.**
>
> **Do not claim the CMS is production-ready until the actual Supabase connection and recovery strategy have been verified.**

### Release Decision Status

Based on the current state of the project:

- **Supabase credentials**: UNAVAILABLE — configuration prepared but runtime verification BLOCKED
- **CA certificate**: NOT YET MOUNTED — must be obtained from Supabase Dashboard
- **IPv6 compatibility**: NOT YET VERIFIED in production hosting environment
- **TLS verification**: NOT YET TESTED — no actual Supabase connection possible; however local Docker PostgreSQL regression tests now pass with `DB_SSLMODE=prefer`
- **Backup/restore plan**: DOCUMENTED but not tested
- **Dedicated role**: CONFIGURATION PREPARED but not yet applied to Supabase project

**Current release decision: CONDITIONAL GO (pending Supabase credential provision and TLS verification)**

Once Supabase credentials are provided and the TLS verification steps are completed, the decision can be updated to GO or NO-GO based on the verification results.