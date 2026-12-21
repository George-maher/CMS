# Production Phase Dependencies

**Date:** 2026-12-20

## Dependency Graph

```text
Phase 0 Preservation & Baseline
  ├── Phase A Environment Isolation
  │     ├── Phase B Supabase TLS Proof ──> Phase C Backup/DR Proof
  │     └── Phase F Docker Runtime Proof
  ├── Phase D PHPStan / Pint / Release Hygiene
  │     └── Phase E Security Review
  └── A + B + C + D + E + F ──> Phase G Full Regression & Playwright ──> Phase H Final Audit
```

## Start/Completion Matrix

| Phase | Can start now? | Hard dependencies | Soft/parallel dependencies | External blocker |
|---|---|---|---|---|
| 0 | Complete (read-only baseline + preservation) | — | — | None |
| A | Yes | Phase 0 | Can run alongside D | Production topology confirmation for final shape |
| B | No (local prep only) | Phase A | — | Supabase host, credentials, CA, IPv6 egress, remote role authorization |
| C | No (script prep only) | Phase B for production proof | Can design/test local isolated restore if Docker becomes available | External backup storage, encryption key/secret store, alert channel, restore target |
| D | Yes | Phase 0 | Can run alongside A | None |
| E | Review can start; final verification after D edits | Phase D; Phase A for env checks | Browser matrix in Phase G | None |
| F | No | Phase A; Docker daemon | Dockerfile hardening can be reviewed without daemon, but not closed | Docker daemon/runner access |
| G | Partially; local tests can start after D/A | A, B, C, D, E, F for complete matrix | Can run local backend/frontend checks incrementally | Supabase credentials and Docker runtime for full acceptance |
| H | No | Phase G evidence and remediation closure | — | All external gates must be resolved or explicitly NO-GO |

## Critical Path

`Phase 0 → Phase A → Phase B (owner) → Phase C (external infrastructure) → Phase G → Phase H`

In parallel: `Phase 0 → Phase D → Phase E → Phase G` and `Phase A → Phase F (Docker daemon) → Phase G`.

The **minimum fixed point** is Phase G/H, which cannot complete while PF-01/PF-02/PF-03 and PF-05 remain blocked.

## Parallelizable Work

- Phase A environment/config remediation and tests.
- Phase D static-analysis remediation and hygiene.
- Local frontend checks and production build (read-only verification; record current results).
- Security code review can begin immediately, but edits touching files in Phase D should be coordinated.

## Escalation / Stop Conditions

- Stop a phase and fix regressions before advancing if tests fail or security assertions weaken.
- Stop and request owner input before remote DB role changes, production migrations, external storage provisioning, destructive restore, or deployment.
- Do not mark PF-01, PF-03, or PF-05 closed based on local tests or documentation alone.
- Maximum 10 remediation iterations per finding before escalating with a different technical approach.
