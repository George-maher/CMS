import type { ApiResponse, ApplicationStatus, LoginPayload, RegisterPayload, User } from '@/types'
import client from './client'

const platformAdminLoginPath = import.meta.env.VITE_PLATFORM_ADMIN_LOGIN_PATH || 'platform-secure-admin-login'

export type AccessState = 'restricted' | 'full'

export interface AuthResult {
  user: User
  token: string
  token_type: string
  application_status?: ApplicationStatus
  rejection_reason?: string | null
  access_state?: AccessState
  /** Short-lived bearer access credential (memory only). */
  expires_in?: number
  expires_at?: string
  /** Rotating refresh credential (memory only; never persisted). */
  refresh_token?: string
  refresh_expires_at?: string
  session_id?: number
}

export interface SessionInfo {
  id: number
  device_name: string | null
  ip_address: string | null
  user_agent: string | null
  last_used_at: string | null
  idle_expires_at: string
  absolute_expires_at: string
  created_at: string | null
  is_current: boolean
}

interface RegisterResult {
  user: User
}

export async function login(payload: LoginPayload): Promise<AuthResult> {
  const { data } = await client.post<ApiResponse<AuthResult>>('/auth/login', payload)
  return data.data
}

export async function platformLogin(payload: LoginPayload): Promise<AuthResult> {
  const { data } = await client.post<ApiResponse<AuthResult>>(`/auth/${platformAdminLoginPath}`, payload)
  return data.data
}

export async function register(payload: RegisterPayload): Promise<RegisterResult> {
  if (payload.avatar instanceof File) {
    const fd = new FormData()
    Object.entries(payload).forEach(([k, v]) => {
      if (v === undefined || v === null) return
      if (k === 'avatar') fd.append('avatar', v as File)
      else fd.append(k, String(v))
    })
    const { data } = await client.post<ApiResponse<{ user: User }>>('/auth/register', fd, {
      headers: { 'Content-Type': 'multipart/form-data' },
    })
    return data.data
  }
  const { data } = await client.post<ApiResponse<{ user: User }>>('/auth/register', payload)
  return data.data
}

export async function logout(): Promise<void> {
  await client.post('/auth/logout')
}

export async function getMe(): Promise<User> {
  const { data } = await client.get<ApiResponse<{ user: User }>>('/auth/me')
  return data.data.user
}

export async function listSessions(): Promise<SessionInfo[]> {
  const { data } = await client.get<ApiResponse<{ sessions: SessionInfo[] }>>('/auth/sessions')
  return data.data.sessions
}

export async function revokeSession(sessionId: number): Promise<void> {
  await client.delete(`/auth/sessions/${sessionId}`)
}

export async function revokeAllSessions(): Promise<void> {
  await client.delete('/auth/sessions')
}
