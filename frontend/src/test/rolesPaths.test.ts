import { describe, expect, it } from 'vitest'
import { usersBasePath } from '@/lib/roles'

/**
 * The member directory is mounted under three prefixes. Hardcoding `/admin`
 * sent Stage Admins to a route their role cannot open.
 */
describe('usersBasePath', () => {
  it('keeps stage roles inside /stage', () => {
    expect(usersBasePath('stage_admin')).toBe('/stage')
    expect(usersBasePath('stage_secretary')).toBe('/stage')
  })

  it('keeps the admin tier on /admin', () => {
    expect(usersBasePath('admin')).toBe('/admin')
    expect(usersBasePath('assistant_admin')).toBe('/admin')
  })

  it('falls back to /admin for unknown or missing roles', () => {
    expect(usersBasePath(null)).toBe('/admin')
    expect(usersBasePath(undefined)).toBe('/admin')
    expect(usersBasePath('servant')).toBe('/admin')
  })
})
