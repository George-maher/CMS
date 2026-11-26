import type { UserRole } from '@/types'

export interface InviteClassRequirementInput {
  /** Backend-granted role for this invitation. */
  role: UserRole | null | undefined
  /** Display name of the class the invitation already pins (if any). */
  pinnedClassName?: string | null
  /** Class the invitee has selected so far. */
  selectedClassId: number | null
}

export interface InviteClassRequirement {
  /** Whether a class is required for this invitation. */
  required: boolean
  /** Whether the requirement is already satisfied. */
  satisfied: boolean
}

/**
 * Single source of truth for the invite-registration class rule.
 *
 * - Members always belong to a class. The invitation may pin one, or the
 *   invitee may choose one from the offered list; either satisfies it.
 * - Servants may be classless (General Secretary stage-less flow). A
 *   class-bound servant invite pins the class on the server, so no manual
 *   selection is ever needed.
 *
 * The form only blocks submission when a required class is missing. This
 * keeps the two invite entry points (`/invite-register` and `/invite/:token`)
 * in agreement and prevents a pinned-class invite from being unsubmitable.
 */
export function inviteClassRequirement(input: InviteClassRequirementInput): InviteClassRequirement {
  const required = input.role === 'member'
  const pinned = Boolean(input.pinnedClassName)
  const satisfied = !required || pinned || input.selectedClassId !== null
  return { required, satisfied }
}
