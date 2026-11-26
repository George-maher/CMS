import type { AxiosError } from 'axios'

/**
 * Helpers for reading the backend's API error contract.
 *
 * Every API error carries `{ success: false, message, code }`; throttled
 * responses additionally carry `retry_after` (seconds) plus the `Retry-After`
 * header. Pages need those two values to show a translatable message instead
 * of a generic "something failed" toast.
 */

/** Longest server-declared wait the interceptor will sit through for a read. */
export const MAX_RATE_LIMIT_RETRY_WAIT_SECONDS = 10

interface ApiErrorPayload {
  code?: string
  retry_after?: number
}

function errorPayload(error: unknown): ApiErrorPayload | null {
  const response = (error as AxiosError<ApiErrorPayload> | null | undefined)?.response
  const data = response?.data
  return data && typeof data === 'object' ? data : null
}

/**
 * Extract a single, user-friendly message from an unknown error (Axios or
 * otherwise). Never returns stack traces, raw response objects, or internal
 * details. Falls back to the provided default when nothing usable is present.
 */
export function getApiErrorMessage(error: unknown, fallback = ''): string {
  const axiosErr = error as { response?: { data?: unknown }; message?: string; code?: string } | null | undefined
  const data = axiosErr?.response?.data
  if (data && typeof data === 'object') {
    const obj = data as Record<string, unknown>
    // Laravel validation bag: { errors: { field: [msg, ...] } }
    const errors = obj.errors
    if (errors && typeof errors === 'object') {
      const messages: string[] = []
      for (const v of Object.values(errors as Record<string, unknown>)) {
        if (Array.isArray(v)) messages.push(...v.map(String))
        else if (typeof v === 'string') messages.push(v)
      }
      if (messages.length > 0) return messages.join('. ')
    }
    if (typeof obj.message === 'string' && obj.message.trim() !== '') {
      return obj.message
    }
  }
  // Network / timeout / no response
  if (!axiosErr?.response) {
    if (axiosErr?.code === 'ECONNABORTED') return fallback || 'Request timed out'
    return fallback || 'Network error'
  }
  return fallback
}

/** Backend error code (e.g. `RATE_LIMITED`), or null when absent. */
export function getApiErrorCode(error: unknown): string | null {
  const code = errorPayload(error)?.code
  return typeof code === 'string' && code !== '' ? code : null
}

/**
 * Seconds the caller must wait before retrying, taken from the response body
 * first and the `Retry-After` header second. Returns 0 when the server did not
 * state a wait, so callers can fall back to a generic message.
 */
export function getRetryAfterSeconds(error: unknown): number {
  const fromBody = errorPayload(error)?.retry_after
  if (typeof fromBody === 'number' && Number.isFinite(fromBody) && fromBody > 0) {
    return Math.ceil(fromBody)
  }

  const headers = (error as AxiosError | null | undefined)?.response?.headers
  const fromHeader = Number(headers?.['retry-after'])
  return Number.isFinite(fromHeader) && fromHeader > 0 ? Math.ceil(fromHeader) : 0
}
