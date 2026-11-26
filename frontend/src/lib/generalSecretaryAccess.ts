/**
 * Frontend visibility policy for the General Secretary (`admin` and
 * `assistant_admin`).
 *
 * The General Secretary must not see or reach the following features in the
 * UI: events, leaderboard, daily verse management, absent members, attendance
 * (including attendance-context configuration) and feedback. This module is
 * the single source of truth used by both the sidebar (what to render) and the
 * route guard (what to allow), so hiding a link can never diverge from
 * blocking the page behind it.
 *
 * This is a UX policy only. The backend remains the authorization boundary;
 * nothing here weakens or replaces server-side checks. Other roles are not
 * affected: the policy only ever matches `/admin/*` and `/assistant-admin/*`
 * paths, which no other role can reach anyway.
 */

/** Roles that share the General Secretary dashboard and restrictions. */
export const GENERAL_SECRETARY_ROLES: readonly string[] = ['admin', 'assistant_admin']

/**
 * Final path segments hidden from the General Secretary under both the
 * `/admin` and `/assistant-admin` prefixes.
 *
 * `attendance` and `attendance-contexts` are separate routes but both belong to
 * the attendance feature area, so both are hidden. Matching is exact or
 * parent-segment based, so `/admin/events/:id` is covered by `events` while
 * unrelated paths are not hidden by prefix accidents.
 */
export const GENERAL_SECRETARY_HIDDEN_SEGMENTS: readonly string[] = [
  'events',
  'leaderboard',
  'verses',
  'absent-members',
  'attendance',
  'attendance-contexts',
  'feedback',
]

const ADMIN_ROUTE_PREFIXES: readonly string[] = ['/admin', '/assistant-admin']

/** True for `admin` and `assistant_admin`, the two General Secretary roles. */
export function isGeneralSecretaryRole(role: string | null | undefined): boolean {
  return role === 'admin' || role === 'assistant_admin'
}

/**
 * Whether a pathname belongs to a feature the General Secretary must not see.
 *
 * Matching is segment-aware, so `/admin/leaderboard` and
 * `/admin/leaderboard/anything` both match while `/admin/attendance-contexts`
 * does not match `/admin/attendance`.
 */
export function isGeneralSecretaryHiddenPath(pathname: string): boolean {
  const path = pathname.replace(/\/+$/, '') || '/'

  return ADMIN_ROUTE_PREFIXES.some((prefix) =>
    GENERAL_SECRETARY_HIDDEN_SEGMENTS.some((segment) => {
      const exact = `${prefix}/${segment}`
      return path === exact || path.startsWith(`${exact}/`)
    }),
  )
}

/**
 * Combined role + path check used by the route guard. Returns false for every
 * role other than `admin`/`assistant_admin`.
 */
export function isRouteHiddenFromGeneralSecretary(
  role: string | null | undefined,
  pathname: string,
): boolean {
  return isGeneralSecretaryRole(role) && isGeneralSecretaryHiddenPath(pathname)
}
