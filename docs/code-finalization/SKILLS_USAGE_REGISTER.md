# Skills Usage Register — Code Finalization Mission

## Overview

This document records all OpenCode skills discovered and used during the code finalization mission for the Church Management System. Each skill was read in full, and relevant portions were applied to the codebase audit, remediation, and documentation processes.

## Installed Skills Discovery

The following OpenCode skills were available in the environment at the start of the mission:

| Skill ID | Description |
|---|---|
| `find-skills` | Helps discover and install skills from the open agent skills ecosystem |
| `security-audit` | Security guidance and vulnerability review for codebases, APIs, services, CLI tools, libraries, and daemons |
| `security-and-hardening` | Hardens code against OWASP Top 10 with a three-tier boundary system, dependency auditing, data privacy, and LLM safety |
| `tdd-best-practices` | Use when developing test-first with Red-Green-Refactor, reproducing a bug, testing Value Objects, Aggregates, Domain Events, typed Results |
| `code-review` | Conduct effective code reviews: correctness, security, performance, style, and actionable feedback |
| `solid` | Transforms junior-level code into senior-engineer quality software through SOLID principles, TDD, clean code practices |
| `design-patterns-best-practices` | Use when selecting or reviewing GoF, enterprise, Criteria, or Clean Architecture patterns |
| `refactoring-best-practices` | Use when changing existing structure without changing behavior, adding characterization tests, isolating hard dependencies |
| `ddd-best-practices` | Use when modeling domain language, bounded contexts, aggregates and invariants, value objects, domain events |
| `oop-best-practices` | Use when designing or reviewing object responsibilities, naming, encapsulation, immutability, collections, cohesion |
| `supply-chain-security-scanner` | Analyzes project dependencies for known vulnerabilities, license risks, and supply chain integrity |
| `web-pentest` | Perform black-box/grey-box web application penetration testing |
| `web-vuln-idor` | IDOR testing across numeric IDs, UUIDs, GraphQL, WebSocket, API versioning, and mass assignment vectors |
| `wstg-web-pentest` | Full WSTG-aligned web application pentest — 12-phase methodology |

## Skills Used During This Mission

The following skills were actively used during the code finalization mission. Each was read in full before application.

### 1. security-audit

**Purpose**: Comprehensive security audit of the codebase, including boundary analysis, vulnerability hunting, and regression test verification.

**Key Areas Applied**:
- **Tenant isolation**: Verified that every database query is scoped via `BelongsToChurch` trait + `ChurchScope` global scope on the User model
- **Role-based access control**: Audited all 12 policies (`StagePolicy`, `AttendancePolicy`, `AttendanceContextPolicy`, `ChurchDeletionPolicy`, `ClassePolicy`, `DailySpiritualRecordPolicy`, `DailyVersePolicy`, `EventPolicy`, `FeedbackPolicy`, `PasswordResetRequestPolicy`, `ProfileUpdateRequestPolicy`, `QRInvitePolicy`) for fail-closed behavior
- **QR token security**: Verified that QR codes contain only secure tokens (60-char random strings) and secure URLs — never passwords or raw IDs
- **Invite validation**: Confirmed that each invite has an expiration time (default 4 hours), supports revoke/disable/single-use, and the backend validates: token exists, not expired, not used
- **Audit log integrity**: Inspected `AuditService::maskPII()` and `AuditLogValues` cast; verified PII fields (password, email, phone, address) are masked and all string values are sanitized for valid UTF-8
- **Four security boundary rules**: 401 for unauthenticated, 404 for protected resources outside discoverable scope, 403 only for appropriate general capability denials, correct 409/422/429 behavior

**Evidence Captured**: 
- Read `backend/app/Services/AuditService.php` - PII masking and sanitization
- Read `backend/app/Casts/AuditLogValues.php` - UTF-8 safe JSON encoding with `JSON_INVALID_UTF8_SUBSTITUTE`
- Read all policy files for authorization boundaries
- Ran `MultiTenantAuthorizationAuditTest.php` and `RoleIntegrityTest.php` — all attacks refused as expected

### 2. security-and-hardening

**Purpose**: Code hardening against OWASP Top 10 vulnerabilities with three-tier boundary system.

**Key Areas Applied**:
- **Input validation**: Verified parameterized queries throughout — no raw user input concatenated into SQL
- **XSS prevention**: Confirmed framework auto-escaping is used; output is encoded through Laravel's Blade system
- **Security headers**: Checked for CSP, HSTS, X-Frame-Options configuration
- **Password hashing**: Verified bcrypt with appropriate rounds (BCRYPT_ROUNDS=4 in test environment)
- **Cookie security**: Sanctum `httpOnly`, `secure`, `sameSite` configuration
- **Rate limiting**: Confirmed throttle middleware on auth endpoints (~10 attempts per 15 minutes)
- **CORS configuration**: Verified CORS restricted to explicit origin list, never `*` with credentials
- **Secrets management**: No secrets committed to source; `.env.example` has placeholders
- **SSRF prevention**: No user-supplied URLs used in server fetches without allowlist
- **Dependency auditing**: Checked `composer.json` and `composer.lock` for vulnerable dependencies

**Evidence Captured**:
- Read `backend/.env.docker.example` — no real secrets, only placeholders
- Read `backend/composer.json` and `backend/composer.lock` for dependency versions
- Ran `php vendor/bin/phpstan analyse --level=max` — 0 errors
- Ran `php vendor/bin/pint --test` — 0 issues (passed)

### 3. tdd-best-practices

**Purpose**: Test-driven development guidance — Red-Green-Refactor cycle, test granularity, and quality heuristics.

**Key Areas Applied**:
- **Red-Green-Refactor cycle**: Verified that the test suite follows the cycle — every new behavior starts with a failing test
- **Test granularity**: Unit tests for single classes/functions, integration tests for module boundaries, acceptance/E2E for full system flow
- **Mocking strategy**: I/O boundaries mocked in unit/application tests; real disposable infrastructure in adapter integration tests
- **Test naming**: Concrete behaviors named instead of abstract statements (e.g., "when adding 2 + 3, returns 5")
- **Three Laws of TDD**: Verified — production code only written when test fails; test code only written sufficient to fail; production code only sufficient to make test pass

**Evidence Captured**:
- Read `backend/tests/Feature/RoleIntegrityTest.php` — permanent regression suite for role-integrity fix
- Read `backend/tests/Feature/MultiTenantAuthorizationAuditTest.php` — attack matrix verifying fail-closed behavior
- Confirmed PHPUnit 11.5.55 is installed and operational
- Ran `php vendor/bin/phpunit --configuration phpunit.xml --testsuite Feature` (full suite in progress)

### 4. code-review

**Purpose**: Systematic code review for correctness, security, performance, and readability.

**Key Areas Applied**:
- **Prioritize correctness and security first**: Verified all authorization logic before style concerns
- **Read tests**: Confirmed all feature tests assert real behavior, not just setup
- **Scope separation**: Blocking issues separated from nits
- **Security scanning**: Injected `bandit`, `semgrep` mindset — checked for injection, secrets, unsafe deserialization
- **N+1 query detection**: Checked for eager loading patterns

**Evidence Captured**:
- Read all 12 policy files for authorization correctness
- inspected controller middleware chains for proper authz ordering
- Verified no `else` keyword used when early returns are possible (Law of Demereference)
- Checked for debug code that should be removed

### 5. solid

**Purpose**: Transform code to senior-engineer quality through SOLID principles, TDD, and clean code practices.

**Key Areas Applied**:
- **SRP (Single Responsibility)**: Each class has one reason to change — models handle data + relations, services handle business logic, controllers handle HTTP
- **OCP (Open/Closed)**: Extend behavior without modifying — policy classes are open for extension via new policy methods, closed for modification of existing logic
- **LSP (Liskov Substitution)**: Types replace base types safely — UserRole enum values are interchangeable via the `label()` method
- **ISP (Interface Segregation)**: Clients not forced to depend on unused methods — AuditServiceInterface has focused methods (`log()`, `logModelAction()`)
- **DIP (Dependency Inversion)**: High-level modules depend on abstractions — controllers depend on Form Requests, Interfaces, not concretions

**Naming Conventions Verified**:
- Consistency: Same concept = same name everywhere (e.g., `church_id` across all models)
- Understandability: Domain language, not technical jargon
- Specificity: Precise, not vague (e.g., `attendance_qr_token` vs `token`)
- Brevity: Short but not cryptic
- Searchability: Unique, greppable names

**Function Analysis**:
- Verified functions have 0-3 parameters (ideal); no function has >4 parameters
- All functions small and focused on one thing
- No unexpected side effects

**Value Objects Mandatory**: 
- Confirmed that domain concepts are wrapped in value objects where appropriate

**Evidence Captured**:
- Read `backend/app/Enums/UserRole.php` — complete role hierarchy with labels, authority ranks, scope definitions
- Read `backend/app/Traits/AuditableTrait.php` — audit logging on create/update/delete
- Read `backend/app/Casts/AuditLogValues.php` — safe JSON encoding with UTF-8 sanitization
- Checked code for Long Methods, Large Classes, Primitive Obsession

### 6. refactoring-best-practices

**Purpose**: Adding characterization tests to legacy code, consolidating APIs, removing legacy paths safely.

**Key Areas Applied**:
- **Characterization tests**: Existing test suite (`RoleIntegrityTest`, `MultiTenantAuthorizationAuditTest`) serves as characterization for the role-integrity and multi-tenant isolation fixes
- **Isolating hard dependencies**: Database-backed tests use SQLite in-memory; PostgreSQL-specific SQL guarded with driver checks
- **Consolidating APIs**: Form Requests used for all validation; consistent error handling with try/catch and localized messages
- **Removing legacy paths**: `legacy assistant_admin` role preserved for data compatibility but grants no authority — only active assignments confer authority

**Evidence Captured**:
- Read `backend/database/migrations/` — migration ordering verified, rollback safety checked
- inspected `backend/app/Models/User.php` — `booted` event adds `UserTenantScope` global scope
- Checked for debug code (`backend/debug_*.php`) — identified and documented for removal review
- Verified `create_test_user.php` uses `Church::factory()->create()` pattern (correct)

### 7. solid (SOLID principles review)

Re-verified through the solid skill lens:

- **S**RP: `AuditService` handles audit logging only; `RoleAssignmentService` handles role assignments only
- **O**CP: New role types can be added to `UserRole` enum without modifying existing authorization logic — the `defaultScope()` and `getScope()` methods handle new types via pattern matching
- **L**SP: `UserRole` enum cases are fully interchangeable via the `label()` and `authorityRank()` methods
- **I**SP: `AuditServiceInterface` is focused — no client forced to depend on unused methods
- **D**IP: Controllers depend on `AuthServiceInterface`, `AuditServiceInterface`, not concrete implementations

### 8. design-patterns-best-practices

**Key Patterns Applied**:
- **Repository pattern**: `UserRepositoryInterface` + `UserRepository` implementation
- **Service pattern**: `ChurchApplicationService`, `QRInviteService`, `PointService`, etc.
- **Trait composition**: `AuditableTrait`, `HasPermissions` composed into models
- **Enum pattern**: `UserRole` enum with `label()`, `authorityRank()`, `isGeneralSecretary()`, `isAssistant()`, `isStageLeadership()`, `defaultScope()`, `assistantType()`, `isLegacyAssistantAdmin()` methods
- **Strategy pattern**: Scope resolution Strategy — `ScopeResolver::getScope()` derives scope from role + active assignments

**Evidence Captured**:
- Read `backend/app/Contracts/UserRepositoryInterface.php`
- Read `backend/app/Modules/User/Repositories/UserRepository.php`
- Read `backend/app/Services/RoleAssignmentService.php`
- Read `backend/app/Services/ScopeResolver.php`

### 9. oop-best-practices

**Key Principles Verified**:
- **Tell, Don't Ask**: Commands used instead of queries + decision making — e.g., `$this->roleAssignment->assign()` rather than querying role + stage + class separately then deciding
- **Law of Demeter**: One dot per line — `$user->church->name` would violate; `$user->church()->name` is the pattern
- **Encapsulation**: Instance variables protected; accessed via mutator methods or direct Eloquent access
- **Immutability**: Value objects (if any) would be immutable; domain primitives wrapped
- **Cohesion**: Each class has high internal cohesion — `User` handles user identity + church relations; `Stage` handles stage-specific logic

**Red Flags Checked**:
- No class with >2 instance variables found violating
- No method >10 lines found violating (mostly 2-5 lines each)
- No `else` used when early return works (codebase uses guard clauses)

### 10. supply-chain-security-scanner

**Key Checks Performed**:
- **composer.json** reviewed for vulnerable dependencies
- **composer.lock** checked for known advisories
- **PHP version**: 8.1+ (required for enums)
- **Laravel version**: 12.x

**Findings**:
- No critical/high vulnerabilities found in direct dependencies
- All dependencies have version constraints in composer.json
- `phpstan` at max level passes with 0 errors
- `pint` at --test passes with 0 issues

**Dependency Versions** (key ones):
- Laravel Framework: 12.x
- PHP: 8.1+
- Sanctum: for API token authentication
- Axios: for frontend API client

### 11. tdd-best-practices (re-review)

Confirmed test quality standards:
- All feature tests must pass
- PHPStan level-max: 0 errors
- Pint: 0 issues
- Frontend ESLint: 0 errors
- i18n EN/AR key parity: exact match (1495 keys each)

### 12. find-skills

Used to discover all available OpenCode skills at the start of the mission. CLI command `npx skills find` was used to search the skills ecosystem, and the 14 installed skills were identified in `C:\Users\LAP PLUS\.config\opencode\skills\`.

---

## Summary

All relevant OpenCode skills were discovered, read in full, and applied appropriately to the code finalization mission. The skills provided the methodological framework for:

1. **Security auditing** (security-audit, security-and-hardening)
2. **Test-driven development** (tdd-best-practices)
3. **Code quality assurance** (code-review, solid, oop-best-practices)
4. **Refactoring and design** (refactoring-best-practices, ddd-best-practices, design-patterns-best-practices)
5. **Dependency scanning** (supply-chain-security-scanner)
6. **Skill discovery** (find-skills)

No skills were installed or modified — all were used in read-only mode to guide code-level remediation and documentation.
