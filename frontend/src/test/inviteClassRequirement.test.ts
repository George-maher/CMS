import { describe, expect, it } from 'vitest'
import { inviteClassRequirement } from '@/lib/inviteClassRequirement'

describe('inviteClassRequirement', () => {
  it('requires a class for members', () => {
    expect(inviteClassRequirement({ role: 'member', pinnedClassName: null, selectedClassId: null })).toEqual({
      required: true,
      satisfied: false,
    })
  })

  it('is satisfied when a member invite pins a class', () => {
    expect(inviteClassRequirement({ role: 'member', pinnedClassName: 'Alpha', selectedClassId: null })).toEqual({
      required: true,
      satisfied: true,
    })
  })

  it('is satisfied when a member selects a class', () => {
    expect(inviteClassRequirement({ role: 'member', pinnedClassName: null, selectedClassId: 7 })).toEqual({
      required: true,
      satisfied: true,
    })
  })

  it('never requires a class for servants (classless is allowed)', () => {
    expect(inviteClassRequirement({ role: 'servant', pinnedClassName: null, selectedClassId: null })).toEqual({
      required: false,
      satisfied: true,
    })
  })

  it('does not require a class for unknown/null roles', () => {
    expect(inviteClassRequirement({ role: null, pinnedClassName: null, selectedClassId: null })).toEqual({
      required: false,
      satisfied: true,
    })
  })
})
