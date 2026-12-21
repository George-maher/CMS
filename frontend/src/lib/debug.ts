import type { AxiosError } from 'axios'

const DEV = import.meta.env.DEV

const SENSITIVE_KEY_PATTERN = /token|password|secret|authorization|cookie|credential/i

function redactString(input: string): string {
  // Redact common JSON/querystring credential fields without touching normal
  // message text.
  return input.replace(
    /((?:refresh_token|access_token|token|password|current_password|new_password|secret|authorization|cookie)["']?\s*[:=]\s*["']?)[^"'&,\s}]+/gi,
    '$1[REDACTED]',
  )
}

/**
 * Deep-clone a log payload while replacing credential-looking fields.
 * Also strips Authorization headers from axios config objects.
 */
export function sanitizeForLog(value: unknown, depth = 0, seen = new WeakSet<object>()): unknown {
  if (depth > 5) return '[Truncated]'
  if (typeof value === 'string') return redactString(value)
  if (value === null || typeof value !== 'object') return value
  if (seen.has(value)) return '[Circular]'
  seen.add(value)

  if (Array.isArray(value)) {
    return value.map(item => sanitizeForLog(item, depth + 1, seen))
  }

  const out: Record<string, unknown> = {}
  for (const [key, raw] of Object.entries(value as Record<string, unknown>)) {
    if (SENSITIVE_KEY_PATTERN.test(key)) {
      out[key] = '[REDACTED]'
    } else {
      out[key] = sanitizeForLog(raw, depth + 1, seen)
    }
  }
  return out
}

export function logError(context: string, ...args: unknown[]) {
  if (!DEV) return
  console.group(`[DEBUG] ${context}`)
  args.forEach((arg, i) => {
    if (arg instanceof Error) {
      console.error(`Error[${i}]:`, redactString(arg.message))
      console.error(`Stack[${i}]:`, arg.stack)
    } else {
      console.error(`Arg[${i}]:`, sanitizeForLog(arg))
    }
  })
  console.groupEnd()
}

export function logCatch(context: string, error: unknown) {
  if (!DEV) return
  const err = error as Error & {
    code?: string
    response?: { status?: number; data?: unknown }
    config?: { url?: string; method?: string; data?: unknown }
  }
  console.group(`[CATCH] ${context}`)
  console.error('Error:', redactString(String(err?.message ?? error)))
  if (err?.stack) console.error('Stack:', err.stack)
  if (err?.code) console.error('Code:', err.code)
  if (err?.response) {
    console.error('Response:', sanitizeForLog({
      status: err.response.status,
      data: err.response.data,
    }))
  }
  if (err?.config) {
    console.error('URL:', sanitizeForLog(err.config.url))
    console.error('Method:', err.config.method)
  }
  console.groupEnd()
}

export function logAxiosError(context: string, error: AxiosError) {
  if (!DEV) return
  const config = error.config
  const response = error.response
  console.group(`[API ERROR] ${context}`)
  console.error('URL:', sanitizeForLog(config?.url))
  console.error('Method:', config?.method?.toUpperCase())
  console.error('Status:', response?.status)
  console.error('Response Body:', sanitizeForLog(response?.data))
  console.error('Request Payload:', sanitizeForLog(config?.data))
  console.error('Error Message:', redactString(error.message))
  console.error('Full Error:', sanitizeForLog({
    name: error.name,
    message: error.message,
    code: error.code,
  }))
  console.groupEnd()
}
