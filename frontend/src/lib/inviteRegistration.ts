import type { TFunction } from 'i18next'
import { inviteClassRequirement } from '@/lib/inviteClassRequirement'
import { filterPhoneInput, validatePhone } from '@/lib/phoneValidation'
import { roleTranslationKey } from '@/lib/roles'
import type { RegisterPayload, UserRole } from '@/types'

/**
 * Shared invite-registration rules for the two invite entry points.
 *
 * `/invite/:token` (InviteLanding) and `/register?token=...` (InviteRegister)
 * are two presentations of the same backend contract: `POST /api/v1/auth/register`.
 * When they each carried their own copy of the validation and payload builder,
 * the server-side contract changed (birthday/phone/address became required) and
 * one page silently kept submitting an incomplete payload — every registration
 * through `/invite/:token` answered 422. Keeping the rules in one module means a
 * contract change is a one-line change here, and both pages follow.
 *
 * Rendering stays per-page: the pages differ in layout and in what they show
 * about the invitation, but the *rules* must not diverge again.
 */

export interface InviteRegistrationFormState {
  name: string
  email: string
  birthday: string
  phone: string
  address: string
  member_address: string
  password: string
  password_confirmation: string
}

export const EMPTY_INVITE_REGISTRATION_FORM: InviteRegistrationFormState = {
  name: '',
  email: '',
  birthday: '',
  phone: '',
  address: '',
  member_address: '',
  password: '',
  password_confirmation: '',
}

export interface InviteRegistrationContext {
  /** Role granted by the invitation, as returned by the backend. */
  role: UserRole | null | undefined
  /** Display name of the class the invitation pins, if any. */
  pinnedClassName: string | null | undefined
  selectedClassId: number | null
  selectedStageId: number | null
  t: TFunction
}

export interface InviteRegistrationErrors {
  /** Mismatched password / confirmation. */
  password: string
  /** Missing or malformed phone number. */
  phone: string
  /** First blocking problem that is not a field error (birthday, address, class). */
  general: string
}

export interface InviteRegistrationValidation {
  valid: boolean
  errors: InviteRegistrationErrors
}

const NO_ERRORS: InviteRegistrationErrors = { password: '', phone: '', general: '' }

/**
 * Validate the registration form against the backend contract.
 *
 * The backend `RegisterRequest` requires name, email, password, invite_token,
 * birthday, phone and address. Mirroring that here is UX only — the server is
 * the boundary — but mirroring it exactly is what stops a page from submitting
 * a payload it already knows will be rejected.
 */
export function validateInviteRegistration(
  form: InviteRegistrationFormState,
  context: InviteRegistrationContext,
): InviteRegistrationValidation {
  const errors: InviteRegistrationErrors = { ...NO_ERRORS }
  let valid = true

  if (form.password !== form.password_confirmation) {
    errors.password = context.t('auth.passwordsDoNotMatch')
    valid = false
  }

  if (!form.phone) {
    errors.phone = context.t('auth.phoneRequired')
    valid = false
  } else {
    const phoneError = validatePhone(form.phone, context.t)
    if (phoneError) {
      errors.phone = phoneError
      valid = false
    }
  }

  if (!form.birthday) {
    errors.general = context.t('auth.birthdayRequired')
    valid = false
  } else if (!form.address.trim()) {
    errors.general = context.t('auth.addressRequired')
    valid = false
  }

  // Members always need a class (pinned by the invite or chosen). Servants may
  // be classless, so they never block on a missing class.
  const requirement = inviteClassRequirement({
    role: context.role,
    pinnedClassName: context.pinnedClassName,
    selectedClassId: context.selectedClassId,
  })
  if (!requirement.satisfied && context.role) {
    errors.general = context.t('auth.classRequiredForRole', {
      role: context.t(roleTranslationKey(context.role)),
    })
    valid = false
  }

  return { valid, errors }
}

/**
 * Build the registration payload from the form.
 *
 * Stage/class are included only when the invitee actually selected them; the
 * backend ignores both whenever the invitation already pins them, and never
 * trusts them to establish the tenant.
 */
export function buildInviteRegistrationPayload(
  form: InviteRegistrationFormState,
  inviteToken: string,
  context: Pick<InviteRegistrationContext, 'selectedStageId' | 'selectedClassId'>,
): RegisterPayload {
  return {
    name: form.name,
    email: form.email,
    password: form.password,
    password_confirmation: form.password_confirmation,
    invite_token: inviteToken,
    ...(form.birthday ? { birthday: form.birthday } : {}),
    ...(form.phone ? { phone: form.phone } : {}),
    ...(form.address ? { address: form.address } : {}),
    ...(form.member_address ? { member_address: form.member_address } : {}),
    ...(context.selectedStageId !== null ? { stage_id: context.selectedStageId } : {}),
    ...(context.selectedClassId !== null ? { class_id: context.selectedClassId } : {}),
  }
}

/** Digits-only phone input, bounded to the expected length. */
export const normalizeInvitePhoneInput = filterPhoneInput
