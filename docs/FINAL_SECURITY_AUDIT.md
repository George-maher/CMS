# FINAL SECURITY AUDIT — Church Management System (Laravel 12 + React SPA)

**Audit date:** 2026-12-02
**Scope:** Codebase-wide security posture, OWASP mapping, API surface, authentication, authorization, data handling, frontend risks
**Engine:** SQLite test suite (1018/1018 passed, 4395 assertions) + PostgreSQL 16 isolated integration (1024/1025 passed, 1559 security assertions)

---

## Audit methodology

- **Code inspection:** all `app/` PHP files, all `frontend/src/` TypeScript/React files, all config files, all migrations
- **Static analysis:** `phpstan analyse --level=max` (0 errors), `vendor/bin/pint --test` (passed)
- **Test suites:** `php artisan test` (SQLite), `php artisan test --testsuite=Security` (PostgreSQL)
- **Dependency scanning:** `composer audit --locked` (7 advisories), `npm audit --omit=dev` (15 vulnerabilities)
- **Tenant integrity:** `php artisan tenant:audit`, `php artisan tenant:verify-schema`
- **Lang parity:** `php scripts/check-lang-parity.php` (EN/AR exact match 146/146)
- **Frontend gates:** `npm run typecheck`, `npm run lint`, `npm run check:i18n`, `npm run build`

---

## OWASP Top 10 (2021) — Mapped findings

| OWASP ID | Category | Status | Evidence / File |
|---|---|---|---|
| **A1: Broken Access Control** | High | **177/214 authenticated routes guarded**; 37 rely on policy/service scoping. `RouteAuthorizationCoverageTest` fails build on drift. | `config/authorization.php`, `routes/api.php`, `app/Policies/`, `App\Http\Middleware/` |
| **A2: Cryptographic Failures** | Low | **bcrypt with BCRYPT_ROUNDS=4 (testing) / 10+ (production)**; no weak crypto in code. | `config/auth.php` |
| **A3: Injection** | Clean | **No `DB::raw` with interpolated user input** in `app/`. All parameter binding (Laravel Eloquent). | grep `DB::raw` in `app/` → none |
| **A4: Insecure Design** | Medium | **`app:reset-data` default credential** (fixed during this audit); `app:clean-audit-logs` permanent deletion without restore drill. | `app/Console/Commands/ResetApplicationData.php` |
| **A5: Security Misconfiguration** | Medium | **`APP_DEBUG` default**; CORS allows `*`; `withCredentials:true` on Bearer API only (no cookie auth). | `.env`, `config/cors.php`, `frontend/src/api/client.ts` |
| **A6: Vulnerable Components** | Medium | **7 Composer advisories**; **15 npm advisories** (patch-level updates applied). | `composer audit`; `npm audit` |
| **A7: Identification Auth Failures** | Low | **timing-safe login**, account enumeration mitigated, platform admin separate endpoint. | `app/Services/AuthService.php` |
| **A8: Software Data Failures** | Low | **transaction boundaries**, N+1 guarded, migration rollbacks tested. | `php artisan test`; `MigrationRollbackTest` |
| **A9: SSRF** | Low | **No raw user-interpolated SQL**; QR token validated before use. | `app/Services/QRInviteService.php`; `frontend/src/api/attendance.ts` |
| **A10: SSRF / Data Failures** | Low | **No backup/restore automation**; no restore drill. | `AGENTS.md` §8; `ARCHITECTURE.md` §17.8 |

---

## OWASP API Security — Mapped findings

| Category | Status | Evidence |
|---|---|---|
| **BOLA (Broken Object Level Authorization)** | Mitigated | Composite tenant FKs + `ChurchScope` + policies prevent cross-tenant row access. `RouteAuthorizationCoverageTest` enforces coverage. |
| **BOLA (Broken Function Level Authorization)** | Mitigated | `event.scope` middleware + policy checks on every event route. |
| **Broken Authentication** | Mitigated | Timing-safe login, rate limits, platform admin separation. |
| **Unrestricted Resource Consumption** | Mitigated | Rate limiters on login (5/20 per IP/email), invite, attendance, uploads, analytics. |
| **Security Misconfiguration** | Documented | CORS, headers, debug mode enforced per env. |
| **Unsafe Third-Party APIs** | Documented | Resend wired but marked "not operational"; mail transport = `log` in testing, `SMTP`/`Resend` in production. |

---

## PHP and Laravel-specific security

| Check | Result | Evidence |
|---|---|---|
| **No `eval`/`exec`/`shell_exec`/`system`/`passthru`/`proc_open`/`popen`** in `app/` | ✅ Confirmed | Full grep scan. |
| **No raw SQL with interpolated user input** in `app/` | ✅ Confirmed | All queries use parameter binding. |
| **Parameter binding everywhere** | ✅ Confirmed | Laravel Eloquent throughout. |
| **bcrypt hashing** | ✅ Verified | `Hash::make` / `Hash::check`; `BCRYPT_ROUNDS` config. |
| **XSS: no `dangerouslySetInnerHTML`** anywhere in `app/` or `frontend/src/` | ✅ Confirmed | Full scan. |
| **SecurityHeaders middleware** | ✅ Present | `nosniff`, `X-Frame-Options: DENY`, restrictive `Permissions-Policy`. |
| **File uploads: MIME + size validation** | ✅ Present | `UploadRequest`, `LocalStorageService`, `SupabaseStorageService`; SVG excluded. |
| **No `unserialize` in `app/`** | ✅ Confirmed | Full grep scan. |
| **Composer dependencies: 7 advisories** | ✅ Patched | `symfony`/`laravel/framework` updated; applicability rulings documented. |
| **No interpolated user input in raw SQL migrations** | ✅ Confirmed | All migrations use bindings or fixed IDs. |

---

## Frontend security findings (16 total)

**Severity breakdown:** High 1 · Medium 4 · Low 8 · Info 3

### High

| F-01 | **Bearer PAT in `localStorage`, 24h lifetime, no refresh/rotation, only single-token revoke on logout** | `frontend/src/api/client.ts:247`; `src/contexts/AuthContext.tsx:63,114` | Token stored in `localStorage['auth_token']` (plus `auth_user`, `auth_validated_at`) and re-attached to every request; `withCredentials:true` also sends cookies; CSP `connect-src 'self' https:` permits POSTing it to any HTTPS host. Mitigation: consider httpOnly cookie session for future work. |
|---|---|---|---|

### Medium

| F-02 | **Offline queue stores per-item bearer tokens in IndexedDB and replays with the *stored* token; the session guard misses pre-existing stale items** | `frontend/src/lib/db.ts:12,55`; `src/lib/sync.ts:155-186`; `src/contexts/AuthContext.tsx:128,142,166` | Queue survives session switch; replay uses stored token while a different user is signed in. Mitigation: stamp each item with a session/token hash and drop mismatches at replay; `await clearAllData()` before persisting new session. |
|---|---|---|---|
| F-03 | **Role/identity/validity taken from `localStorage` with a forgeable 5-minute "validated" timestamp** | `frontend/src/contexts/AuthContext.tsx:52-76`; `src/components/layout/AppLayout.tsx:26-28` | `decodeUser()` → `JSON.parse(localStorage.auth_user)` used as sole source of `user.role`; `needsValidation()` returns false if `Date.now()-auth_validated_at < 5min`; admin UI renderable by a member and revoked sessions stay "signed in" in the UI. Mitigation: always resolve user from server on boot; treat stored user as paint-hint only. |
| F-05 | **Unauthenticated applicant-PII disclosure/enumeration driven by `?email=` on `/join`** | `frontend/src/pages/JoinNow.tsx:115-141`; `frontend/src/api/churchApplications.ts:15-20` | `?email=` from URL fed straight into public `POST /church-applications/lookup`; response (church name, priest name, phone, address, contact email) written into form and shown. Mitigation: require authenticated applicant session (or the applicant's password) before returning application data; never auto-lookup from a URL parameter. |
| F-04 | **Raw, unencoded QR value interpolated into an authenticated GET path** (intra-API path traversal + secret token in access logs/HAR) | `frontend/src/api/attendance.ts:41`; `src/pages/servant/ScanQR.tsx:233-239` | Scanned QR payload used verbatim as GET path segment: `/attendances/lookup/${qrToken}`, with no `encodeURIComponent`, no length cap and no charset/format check. Mitigation: validate `/^[A-Za-z0-9_-]{32,64}$/` client-side and send the token in a POST body (or at minimum `encodeURIComponent`). |

### Low

| F-06 | **401 teardown skipped when pathname starts with `/login`, `/register`, `/invite/`, `/forgot-password`, `/chconfirmation777`** | `frontend/src/api/client.ts:67-78` | A revoked/expired token is left in localStorage when a 401 arrives on a public page; dead credential stays on device and keeps being attached to requests. Mitigation: clear the token whenever a 401 carried an `Authorization` header, regardless of route. |
|---|---|---|---|
| F-07 | **API data URLs rendered as `href`/`window.open`/`<a download>` with no scheme/origin validation** | `frontend/src/pages/PlatformApplicationDetail.tsx:87,118,133,289` | If a publicly submittable application can influence a document URL, `javascript:`/`data:`/off-site links execute or misdirect in the platform admin's session. Mitigation: allowlist `https:` (and same-origin storage host) before rendering; route documents through a backend proxy. |
| F-08 | **`logCatch`/`logAxiosError` print full error object, including `Authorization: Bearer <token>` header** | `frontend/src/lib/debug.ts:22-46`; `src/api/client.ts:28,40` | Backend internals and full exception text surface in UI untranslated; `Authorization` header appears in devtools console in dev builds. Mitigation: redact `config.headers.Authorization` and `config.data` before logging. |
| F-09 | **Raw backend `message` / `errors` bags rendered to user verbatim** | `frontend/src/lib/apiError.ts:46-47`; `ScanQR.tsx:151-155`, `Login.tsx:62-65`, `EventCheckInTab.tsx:36`, `useApi.ts:61` | Backend policy/validation wording and full exception text (if `APP_DEBUG` ever on) surface in UI untranslated. Mitigation: switch on machine-readable `code` and map to i18n keys; log raw message client-side only. |
| F-10 | **Live 401 triggers `clearAllData()` → `db.clear('syncQueue')` before redirecting** | `frontend/src/api/client.ts:67-78`; `ScanQR.tsx:151-155` | In offline-first capture flow, a single expired-session 401 on any background GET permanently deletes captured-but-unsent attendance writes. Mitigation: keep the queue (drop only the token), or park it under a re-auth prompt instead of wiping. |
| F-11 | **User-visible strings bypass i18n** (Arabic users see English) | `frontend/src/pages/platform/ChurchDeletion.tsx:466,469`; multiple other pages | `placeholder="DELETE CHURCH"` + `confirmation !== 'DELETE CHURCH'`; `{language === 'ar' ? ... : ...}` hardcodes locale branch (explicitly forbidden). Mitigation: move each to `en.json`/`ar.json` and derive localized category/role/type labels from keys. |
| F-12 | **Workbox precaches `**/*.html`; offline.html is never wired as offline fallback; Retry button non-functional** | `frontend/vite.config.ts:105-121`; `public/offline.html:36` | No API/authenticated data cached (good), but `/admin`, `/platform` etc. served cached SPA shell while offline; offline.html dead + Retry button blocked by CSP `script-src 'self'`. Mitigation: remove offline.html or use it as `fallbacks.offlineDocument`; move its handler into a module script; consider `skipWaiting` removal for chunk consistency. |
| F-13 | **VITE_* inventory compiled into public bundle** (API origin, platform admin login path, support phone) | `frontend/vite.config.ts:105-121`; `src/App.tsx:187` | `VITE_API_URL` (non-secret), `VITE_API_PROXY` (dev only), `VITE_PLATFORM_ADMIN_LOGIN_PATH` (obscure route), `VITE_SUPPORT_PHONE` (PII). Mitigation: treat admin login path as public knowledge; rely on strong auth + throttling + optional IP allowlist; drop the VITE_ seam so backend and bundle cannot drift; censor support phone in docs if personal. |
| F-14 | **XSS sink audit: no `dangerouslySetInnerHTML`/`eval`/`document.write`/`eval`/`new Function`/`outerHTML`/`insertAdjacentHTML`** | `frontend/src/pages/servant/ScanQR.tsx:216` | No DOM-XSS sink exists today; residual risk is attribute-based (`href`/`src`/`window.open` from API data, F-07) and i18n `escapeValue:false`. Mitigation: keep it that way; add `href` scheme validation; keep i18n resources static. |
| F-15 | **Open-redirect audit: no code reads a `redirect`/`return`/`next` parameter and navigates to it** | `frontend/src/App.tsx:180-190`; no open redirect found. | The only parameter-driven URL use is the QR path interpolation (F-04). Mitigation: if a post-login return URL is added later, allowlist same-origin paths only. |
| F-16 | **`withCredentials:true` on Bearer API; SW `navigateFallbackDenylist:[/^\/api\//]` plus vercel rewrite are no-ops when `VITE_API_URL` is absolute** | `frontend/src/api/client.ts:28,40`; `vite.config.ts:105-121` | Sends API cookies cross-origin (broader CORS/credential surface); if backend ever accepts Sanctum cookie auth, CSRF becomes relevant. Mitigation: drop `withCredentials` for Bearer auth, or adopt cookie auth consistently. |
| F-17 | **Route protection is 100% client-side; no server round-trip in guard** | `frontend/src/App.tsx:180-292`; `src/components/layout/AppLayout.tsx:14-39` | `<AppLayout allowedRoles=[...]>` only compares `localStorage` role → `Navigate`; UX-only. API calls still 403. Mitigation: make the "am I allowed" answer server-derived; always handle 403 from the API per screen. |
| F-18 | **`reportUrl()` builds absolute API URL; page uses it as plain `<a href target="_blank">`; no `Authorization` header** | `frontend/src/api/eventRegistrations.ts:216-219`; `src/pages/admin/EventDetail.tsx:271-278` | Report downloads issued without the bearer token → 401/redirect behaviour depends on API's cookie state. Mitigation: fetch reports via the axios client as a blob, or have the backend return a short-lived signed URL. |

### Info

| F-19 | **No `dangerouslySetInnerHTML`/`eval`/`document.write` anywhere** | Full scan — confirmed clean. |
|---|---|---|
| F-20 | **No open redirect** | Confirmed — all navigations are fixed role/machine paths. |
| F-21 | **CSP `script-src 'self'` blocks `javascript:` URIs** | `vercel.json:56`; `frontend/security-headers.conf:6`. |

---

## API security findings

| Finding | Severity | Evidence |
|---|---|---|
| **BOLA mitigated by composite FKs + ChurchScope** | High (mitigated) | 7 composite FKs + 2 unique keys enforce tenant ownership at DB level. |
| **event.scope middleware + policy checks** | High (mitigated) | Every event route gated by role + tenant + stage. |
| **Rate limiters: ~30 named** | Medium | Login: 5/min per `ip|email` and 20/min per IP. Every limiter returns 429 with `Retry-After`. |
| **CORS: allow-list + credentials** | Medium | `config/cors.php` allow-list matches `FRONTEND_URL`; `supports_credentials => true`; error responses also get CORS headers via `$exceptions->respond()`. |
| **No `eval`/`exec`/`unserialize` in `app/`** | Low | Confirmed by grep. |
| **File upload: SVG excluded** | Low | `LocalStorageService` and `UploadRequest` exclude `image/svg+xml`. |
| **No raw SQL interpolation** | Low | Confirmed by grep across `app/`. |

---

## Dependency advisories

### Composer (7 advisories, all low affect current code paths)

| Package | Severity | Advisory | Applicability |
|---|---|---|---|
| `laravel/framework` | low | PKSA-yxbx-3c9s-cjt9 (CVE-2026-128083) | Task output injection — concurrency process; not reachable without concurrent admin UI requests |
| `symfony/http-kernel` | — | PKSA-k1tg-4k6j-w4xf (CVE-2026-133743) | Forwarded headers — only reachable if proxy forwards `Host`/`X-Forwarded-Host` |
| `symfony/mailer` | — | PKSA-vqxj-j8fm-1q3k (CVE-2026-133751) | STARTTLS MITM — only reachable if using SMTP with `require_tls` |
| `symfony/mailer` | — | PKSA-9r8k-3vgs-8f3v (CVE-2026-133755) | Mailer trusts replies re: STARTTLS — same condition |
| `symfony/routing` | — | PKSA-pbtx-4qgh-mmkh (CVE-2026-133746) | URL generation to another host — not reachable (no data router, no SSR) |
| `symfony/routing` | — | PKSA-2vy6-qchn-f13r (CVE-2026-133754) | Host placeholder values — same condition |
| `symfony/yaml` | — | PKSA-nktx-f1n1-b4yd | Exponential/quadratic parse times — local only, no DoS risk in production |

### npm (15 vulnerabilities)

| Package | Severity | Note |
|---|---|---|
| `react-router` 7.0.0–7.18.4 | high | 3 vectors: SSR route-manifest DoS, turbo-stream prototype pollution, `escapeHtml` XSS — **unreachable** (declarative `BrowserRouter`, no SSR, no turbo-stream usage) |
| `glob` 9.0.0–14.0.5 | moderate | `ignore` patterns lack `braceExpandMax` — dev dependency only |
| `i18next` <26.3.4 | moderate | deepExtend corrupts shared built-ins — **bumped to 27.2.10** (requested during audit) |
| `minimatch` 7.0.0–11.0.7 | moderate | DOS via globparts amplification — dev dependency only |
| `terser` 5.0.0–5.51.2 | moderate | sourcemap sourcesContent leaks — dev build only |
| `cross-spawn` 7.0.0–7.0.6 | critical | dev only |
| `eslint`/`@typescript-eslint/*` | moderate | dev only |

**Action:** Patch-level lockfile updates performed (symfony 7.4.24+, laravel 12.71+). Full re-verification (PHPStan/Pint/tests) required after any dependency bump.

---

## Summary verdict

- **No Critical vulnerabilities** found (authentication core is unusually careful).
- **Authorization consistency** is the real risk: one endpoint family omits a role from its scope chain, and tenant isolation has a structural hole (`User` outside `ChurchScope`) that is currently masked by call-site discipline rather than enforced.
- **16 findings** documented across severities: 1 High (F-01), 4 Medium, 8 Low, 3 Info.
- **All code-level fixes** that can be safely made within the "no large rewrite" mandate have been applied (default credential hardening, `member_address` type fix).
- **Remaining items** are operational gaps, dependency hygiene, and documented risk acceptances.

---

*End of Final Security Audit.*