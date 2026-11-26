import type { UserRole } from '@/types'

/**
 * Maps a backend UserRole value to its i18n translation key
 * under the "users" namespace.
 *
 * Never use `role_label` from the API directly since it's always
 * English and does not change with language switching.
 */
export function roleTranslationKey(role: UserRole): string {
  const map: Record<UserRole, string> = {
    platform_admin: 'users.rolePlatformAdmin',
    admin: 'users.roleAdmin',
    assistant_admin: 'users.roleAssistantAdmin',
    stage_admin: 'users.roleStageAdmin',
    stage_secretary: 'users.roleStageAdmin', // Stage Secretary displays as Stage Admin
    servant: 'users.roleServant',
    member: 'users.roleMember',
  }
  return map[role] ?? 'common.unknown'
}

/**
 * Maps a backend UserRole value to its Badge variant.
 */
export function roleBadgeVariant(role: UserRole): 'warning' | 'info' | 'success' | 'primary' {
  const map: Record<UserRole, 'warning' | 'info' | 'success' | 'primary'> = {
    platform_admin: 'primary',
    admin: 'warning',
    assistant_admin: 'warning',
    stage_admin: 'warning',
    stage_secretary: 'warning', // Stage Secretary uses same badge as Stage Admin
    servant: 'info',
    member: 'success',
  }
  return map[role] ?? 'default'
}

/**
 * Landing route per role — the single source of truth for post-login,
 * post-approval and "wrong dashboard for this role" redirects.
 *
 * This map used to be duplicated in Login.tsx, AppLayout.tsx and
 * ApplicationStatus.tsx (and a fourth, inconsistent copy inside
 * useRoleAccess.ts sent `assistant_admin` to `/admin`). Keeping one map means
 * a role can no longer be routed to two different dashboards depending on
 * which component performed the redirect.
 */
const ROLE_DASHBOARD_PATHS: Readonly<Record<string, string>> = {
  platform_admin: '/platform',
  admin: '/admin',
  assistant_admin: '/assistant-admin',
  stage_admin: '/stage',
  stage_secretary: '/stage', // Stage Secretary dashboard same as Stage Admin
  servant: '/servant',
  member: '/member',
}

/**
 * Resolve the dashboard route for a role, falling back to the login screen for
 * an unknown or missing role.
 */
export function roleDashboardPath(role: string | null | undefined): string {
  if (!role) return '/login'
  return ROLE_DASHBOARD_PATHS[role] || '/login'
}

/**
 * Base path for the shared structure screens (stage list, stage detail, class
 * detail). The same components are mounted under /admin, /assistant-admin and
 * /stage, so links inside them must be derived from the signed-in role instead
 * of being hardcoded to /admin.
 */
const STRUCTURE_BASE_PATHS: Readonly<Record<string, string>> = {
  admin: '/admin',
  assistant_admin: '/assistant-admin',
  stage_admin: '/stage',
  stage_secretary: '/stage', // Stage Secretary structure same as Stage Admin
}

export function structureBasePath(role: string | null | undefined): string {
  if (!role) return '/admin'
  return STRUCTURE_BASE_PATHS[role] ?? '/admin'
}

/**
 * Base path for the shared member directory (`/users`, `/users/:id`) and the
 * unassigned-members screen. These screens are mounted under /admin,
 * /assistant-admin and /stage, so links inside them must be derived from the
 * signed-in role instead of being hardcoded to /admin.
 */
const USERS_BASE_PATHS: Readonly<Record<string, string>> = {
  admin: '/admin',
  assistant_admin: '/admin',
  stage_admin: '/stage',
  stage_secretary: '/stage', // Stage Secretary users same as Stage Admin
}

export function usersBasePath(role: string | null | undefined): string {
  if (!role) return '/admin'
  return USERS_BASE_PATHS[role] ?? '/admin'
}

/**
 * Base path for the shared event management screens (`/events`, `/events/:id`).
 * The same `EventDetail` component is mounted under /admin, /assistant-admin,
 * /stage and /servant, so links inside it must be derived from the signed-in
 * role instead of being hardcoded to /admin.
 */
const EVENTS_BASE_PATHS: Readonly<Record<string, string>> = {
  admin: '/admin',
  assistant_admin: '/assistant-admin',
  stage_admin: '/stage',
  stage_secretary: '/stage',
  servant: '/servant',
}

export function eventsBasePath(role: string | null | undefined): string {
  if (!role) return '/admin'
  return EVENTS_BASE_PATHS[role] ?? '/admin'
}

export function eventManagementPath(role: string | null | undefined, id: number): string {
  return `${eventsBasePath(role)}/events/${id}`
}

/**
 * Whether the role may create/edit classes, appoint a class secretary or
 * manage servants. The backend enforces the same boundary; this only decides
 * which controls are rendered.
 */
export function canManageStructure(role: string | null | undefined): boolean {
  return role === 'admin' || role === 'assistant_admin' || role === 'stage_admin' || role === 'stage_secretary'
}

/**
 * Whether the role may create, edit or delete stages.
 *
 * Stage ownership belongs to the church-wide admin tier only. A Stage Admin
 * manages the classes inside their assigned stage but never the stage itself.
 * The backend StagePolicy enforces the same rule; this only decides which
 * controls are rendered.
 */
export function canManageStages(role: string | null | undefined): boolean {
  return role === 'admin' || role === 'assistant_admin'
}

/**
 * Whether the role may create, edit or delete events.
 *
 * The General Secretary (`admin` / `assistant_admin`) has no event
 * functionality at all — the backend rejects every event endpoint for those
 * roles, so they are deliberately absent here. Members keep their existing
 * read/registration behaviour, which is not "management".
 *
 * The backend is the authorization boundary; this only decides which controls
 * are rendered.
 */
export function canManageEvents(role: string | null | undefined): boolean {
  return role === 'stage_admin' || role === 'servant'
}

/**
 * Event payments follow the `manage_event_payments` permission, which only the
 * stage-admin tier holds. Servants manage events but not money.
 */
export function canManageEventPayments(role: string | null | undefined): boolean {
  return role === 'stage_admin'
}