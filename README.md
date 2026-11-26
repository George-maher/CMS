# Church Management System (CMS)

**PROPRIETARY SOFTWARE — All Rights Reserved**

Copyright (c) 2026 Church Management System. Unauthorized copying,
modification, distribution, or use of this software is strictly
prohibited.

---

A production-grade church management platform with QR-based attendance
tracking, role-based dashboards, and comprehensive member management.

## ⚠️ Legal Notice

This software is **proprietary and confidential**. It is protected by
copyright law and international treaties. See the [LICENSE](LICENSE) file
for complete terms.

**You may NOT:**
- Copy, modify, or distribute this software without written permission
- Use this software for commercial purposes without a license agreement
- Reverse engineer, decompile, or disassemble the software
- Fork, republish, or host this as an open-source project
- Use any portion of the source code in other projects

**You MAY:**
- Use the software as authorized by a valid license agreement
- Evaluate the software for potential purchase under a trial license

## Tech Stack

| Layer | Technology |
|-------|-----------|
| **Backend** | Laravel 12 + PHP 8.2+ (CI: 8.3) |
| **Frontend** | React 19 + TypeScript + TailwindCSS 4 |
| **Database** | PostgreSQL 15+ (validated on 18.4) |
| **Storage** | Supabase Storage (native REST API) |
| **Email** | Laravel Mail, queue-backed (Resend transport by default; SMTP supported) |
| **Queue** | Laravel Database Queue |
| **Auth** | Laravel Sanctum (token-based) |
| **Infrastructure** | Docker + Nginx |

See [ARCHITECTURE.md](ARCHITECTURE.md) for the authoritative system design:
tenancy, roles, QR/attendance/points, security controls, testing and deployment.

## Architecture

```
┌─────────────┐     ┌─────────────┐     ┌──────────────────┐
│   Vercel    │────▶│   Railway   │────▶│    PostgreSQL    │
│  (Frontend) │     │  (Backend)  │     │   (primary DB)   │
└─────────────┘     │  + Worker   │     └──────────────────┘
                    │ + Scheduler │
                    └──────┬──────┘
                           │
              ┌────────────┴────────────┐
              ▼                         ▼
     ┌─────────────────┐       ┌──────────────────┐
     │ Supabase Storage│       │   Laravel Mail   │
     │ (files/avatars) │       │ (queue-backed)   │
     └─────────────────┘       └──────────────────┘
```

## Feature

- **Authentication**: Invite-only registration, Login, Logout, Email Verification, Admin-approved Password Reset Requests
- **Role System**: Platform Admin, Church Admin, Assistant Admin, Stage Admin, Stage Secretary, Servant, Member
- **QR Invites**: Admin→Servant, Servant→Member, Attendance QR with expiry & usage limits
- **Attendance Tracking**: QR scanning, member lookup, duplicate prevention, context-based
- **Points System**: Automatic attendance points, bonus points, leaderboards
- **Events**: Create, manage and target by stage/class; registrations, payments, accommodation, buses, schedules, check-in and reactions
- **Feedback**: Submit, reply, resolve with anonymity option
- **Notifications**: Event, feedback, points, general notifications
- **Church Management**: Applications, approval, soft/hard deletion with recovery
- **Structure**: Stages and classes with servant assignments
- **Daily Verses**: Manage and activate daily bible verses
- **Multi-language**: English and Arabic (RTL) support

## Commercial Licensing

This software is **NOT open source**. It is proprietary commercial software.

For licensing inquiries:
- **Commercial License**: enterprise@churchmanager.app
- **Evaluation License**: legal@churchmanager.app
- **Partnerships**: partners@churchmanager.app

### License Types Available

| License Type | Use Case |
|-------------|----------|
| **Single Church** | One church, self-hosted |
| **Multi-Church** | Multiple churches under one organization |
| **Enterprise SaaS** | Hosted service for multiple customers |
| **Evaluation** | 30-day trial for evaluation purposes |

## Quick Start (Docker — Evaluation Only)

```bash
# 1. Clone the repository (authorized users only)
git clone <repository-url>
cd church-manager

# 2. Copy the backend environment file
cp backend/.env.example backend/.env

# 3. Configure your environment in backend/.env
#    Set APP_KEY (php artisan key:generate) and PLATFORM_ADMIN_EMAIL.
#    Leave PLATFORM_ADMIN_PASSWORD empty to generate one at seed time.

# 4. Start the stack (PostgreSQL, API, nginx, frontend, worker, scheduler)
docker compose up -d

# 5. Access the application
#    API / nginx: http://localhost:8000
#    Frontend:    http://localhost:5173
#    Health:      http://localhost:8000/health
```

PostgreSQL is published on host port `5433` so it does not collide with a local
installation. See [ARCHITECTURE.md](ARCHITECTURE.md) §16 for production
deployment (Railway + Vercel).

## Security

See [SECURITY.md](SECURITY.md) for our security policy and vulnerability
reporting process.

## Intellectual Property

This project includes third-party open-source components under their
respective licenses (see [NOTICE](NOTICE) for attribution). All original
code, design, and intellectual property is proprietary.

## Support

- **Documentation**: Available to licensed customers
- **Technical Support**: enterprise@churchmanager.app
- **Security Issues**: security@churchmanager.app

---

© 2026 Church Management System. All Rights Reserved.
