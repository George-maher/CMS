import { useEffect, useRef, useState } from 'react'
import { useSearchParams, useNavigate } from 'react-router-dom'
import { validateQRToken } from '@/api/qr'
import { useAuth } from '@/hooks/useAuth'
import { useTheme } from '@/hooks/useTheme'
import { useTranslation } from 'react-i18next'
import toast from 'react-hot-toast'
import { Church, Eye, EyeOff, Loader2, XCircle, CheckCircle, Sun, Moon } from 'lucide-react'
import LoadingSpinner from '@/components/common/LoadingSpinner'
import ImageUpload from '@/components/common/ImageUpload'
import InviteStageClassSelector from '@/components/invite/InviteStageClassSelector'
import { validatePhone as validatePhoneUtil } from '@/lib/phoneValidation'
import {
  buildInviteRegistrationPayload,
  EMPTY_INVITE_REGISTRATION_FORM,
  normalizeInvitePhoneInput,
  validateInviteRegistration,
} from '@/lib/inviteRegistration'
import { logCatch } from '@/lib/debug'
import { getApiErrorMessage } from '@/lib/apiError'
import { roleDashboardPath, roleTranslationKey } from '@/lib/roles'
import type { ClasseInfo, StageInfo } from '@/api/qr'
import type { RegisterPayload, User, UserRole } from '@/types'

export default function InviteRegister() {
  const { register: authRegister } = useAuth()
  const { t } = useTranslation()
  const { theme, toggleTheme, language, setLanguage } = useTheme()
  const [searchParams] = useSearchParams()
  const token = searchParams.get('token')
  const navigate = useNavigate()

  const [validating, setValidating] = useState(() => !!token)
  const [inviteValid, setInviteValid] = useState(false)
  const [inviteType, setInviteType] = useState('')
  const [inviteRole, setInviteRole] = useState<UserRole | null>(null)
  const [churchName, setChurchName] = useState<string | null>(null)
  const [className, setClassName] = useState<string | null>(null)
  const [stageName, setStageName] = useState<string | null>(null)
  const [inviteStageId, setInviteStageId] = useState<number | null>(null)
  const [error, setError] = useState(() => token ? '' : t('auth.noTokenProvided'))
  const [submitted, setSubmitted] = useState(false)
  const [registeredUser, setRegisteredUser] = useState<User | null>(null)
  const [form, setForm] = useState(EMPTY_INVITE_REGISTRATION_FORM)
  const [avatar, setAvatar] = useState<File | null>(null)
  const [submitting, setSubmitting] = useState(false)
  const [showPassword, setShowPassword] = useState(false)
  const [showConfirmPassword, setShowConfirmPassword] = useState(false)
  const [passwordError, setPasswordError] = useState('')
  const [phoneError, setPhoneError] = useState('')
  const redirectTimer = useRef<ReturnType<typeof setTimeout> | null>(null)

  // Stage/class selection state
  const [selectedStageId, setSelectedStageId] = useState<number | null>(null)
  const [selectedClassId, setSelectedClassId] = useState<number | null>(null)
  const [stages, setStages] = useState<StageInfo[]>([])
  const [classes, setClasses] = useState<ClasseInfo[]>([])

  useEffect(() => {
    if (!token) return
    validateQRToken(token).then((result) => {
      if (result.valid) {
        setInviteValid(true)
        setInviteType(result.type)
        setInviteRole(result.role ?? null)
        setChurchName(result.church_name ?? null)
        setClassName(result.class_name ?? null)
        setStageName(result.stage_name ?? null)
        setInviteStageId(result.stage_id ?? null)
        // Church-scoped options for the dependent picker. They come with the
        // token-authorized validation response; no extra public endpoint.
        setStages(result.stages ?? [])
        setClasses(result.classes ?? [])
      } else if (result.error_code) {
        // Class-binding problems are actionable: ask the inviter for a new QR.
        setError(t('auth.inviteClassInvalid'))
      } else {
        setError(t('auth.inviteExpired'))
      }
    }).catch((err: unknown) => {
      logCatch('InviteRegister.validateToken', err)
      setError(getApiErrorMessage(err, t('auth.inviteExpired')))
    }).finally(() => setValidating(false))
  }, [token, t])

  useEffect(() => () => {
    if (redirectTimer.current) clearTimeout(redirectTimer.current)
  }, [])

  const validatePhone = (phone: string): string => {
    if (!phone) return ''
    return validatePhoneUtil(phone, t)
  }

  const handlePhoneChange = (value: string) => {
    const digits = normalizeInvitePhoneInput(value)
    setForm({ ...form, phone: digits })
    setPhoneError(validatePhone(digits))
  }

  const validateForm = (): boolean => {
    setPasswordError('')
    setPhoneError('')
    setError('')

    const { valid, errors } = validateInviteRegistration(form, {
      role: inviteRole,
      pinnedClassName: className,
      selectedClassId,
      selectedStageId,
      t,
    })

    if (errors.password) setPasswordError(errors.password)
    if (errors.phone) setPhoneError(errors.phone)
    if (errors.general) setError(errors.general)

    return valid
  }

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault()
    if (!validateForm()) return
    setSubmitting(true)
    setError('')
    try {
      // Build payload with stage and class selection. The backend ignores
      // these values whenever the invitation already pins them.
      const payload: RegisterPayload & { avatar?: File | null } = {
        ...buildInviteRegistrationPayload(form, token!, {
          selectedStageId,
          selectedClassId,
        }),
        ...(avatar ? { avatar } : {}),
      }

      const createdUser = await authRegister(payload)
      setRegisteredUser(createdUser)
      setSubmitted(true)
      // The role is authoritative: it came from the backend, never from the
      // invite type on the client. A Stage Admin lands on the Stage Admin
      // dashboard; an unauthenticated visit is bounced to login by the route
      // guard and then routed by role after signing in.
      redirectTimer.current = setTimeout(() => navigate(roleDashboardPath(createdUser.role)), 2000)
    } catch (err: unknown) {
      logCatch('InviteRegister.submit', err)
      const msg = getApiErrorMessage(err, t('auth.registerFailed'))
      setError(msg)
      toast.error(msg)
    } finally { setSubmitting(false) }
  }

  const goToDashboard = () => {
    if (redirectTimer.current) {
      clearTimeout(redirectTimer.current)
      redirectTimer.current = null
    }
    if (registeredUser) navigate(roleDashboardPath(registeredUser.role))
  }

  const toggleLang = () => setLanguage(language === 'en' ? 'ar' : 'en')

  const topBar = (
    <div className="mb-4 flex items-center justify-between">
      <div className="flex items-center gap-2">
        <div className="flex h-8 w-8 items-center justify-center rounded-lg bg-primary-600">
          <Church className="h-5 w-5 text-white" />
        </div>
        <span className="text-sm font-bold">{t('app.name')}</span>
      </div>
      <div className="flex items-center gap-2">
        <button onClick={toggleTheme} className="btn-ghost btn-icon rounded-lg" aria-label={t('theme.toggleTheme')}>
          {theme === 'dark' ? <Sun className="h-4 w-4" /> : <Moon className="h-4 w-4" />}
        </button>
        <button onClick={toggleLang} className="btn-ghost btn-sm border min-w-[40px]">
          {t('language.' + (language === 'en' ? 'ar' : 'en'))}
        </button>
      </div>
    </div>
  )

  if (validating) {
    return (
      <div className="flex min-h-screen items-center justify-center bg-surface-secondary p-4">
        <div className="w-full max-w-md">
          {topBar}
          <LoadingSpinner className="py-20" />
        </div>
      </div>
    )
  }

  if (submitted) {
    return (
      <div className="flex min-h-screen items-center justify-center bg-surface-secondary p-4">
        <div className="w-full max-w-md">
          {topBar}
          <div className="card p-8 text-center">
            <div className="mx-auto mb-4 flex h-16 w-16 items-center justify-center rounded-full bg-success-light">
              <CheckCircle className="h-8 w-8 text-success" />
            </div>
            <h2 className="text-lg font-semibold">{t('common.confirm')}</h2>
            <p className="mt-2 text-sm text-secondary">{t('auth.registeredSuccessfully')}</p>
            <div className="mt-4 p-3 rounded-lg bg-primary-50 dark:bg-primary-900/20 text-start text-sm">
              <p className="font-medium text-primary-800 dark:text-primary-300">{t('auth.invitationAccepted')}</p>
              {registeredUser && (
                <p className="mt-1 text-primary-700 dark:text-primary-300">
                  {t('auth.registeredAs')}: <strong>{t(roleTranslationKey(registeredUser.role))}</strong>
                </p>
              )}
              {registeredUser?.stage && (
                <p className="mt-1 text-primary-700 dark:text-primary-300">
                  {t('qr.stageLabel')}: <strong>{registeredUser.stage.name}</strong>
                </p>
              )}
              {registeredUser?.role === 'stage_admin' && (
                <p className="mt-1 text-primary-600 dark:text-primary-400">{t('auth.stageAdminRegisteredNote')}</p>
              )}
              {registeredUser?.role === 'stage_secretary' && (
                <p className="mt-1 text-primary-600 dark:text-primary-400">
                  {t('auth.invitedAsStageSecretary')}: <strong>{t('users.roleStageSecretary')}</strong>
                </p>
              )}
              <p className="mt-1 text-primary-600 dark:text-primary-400">{t('auth.signInWithNewCredentials')}</p>
            </div>
            <p className="mt-2 text-xs text-muted">{t('auth.redirectingToDashboard')}</p>
            <button onClick={goToDashboard} className="btn-primary btn-md mt-4 w-full">
              {t('auth.continueToDashboard')}
            </button>
          </div>
        </div>
      </div>
    )
  }

  if (!inviteValid) {
    return (
      <div className="flex min-h-screen items-center justify-center bg-surface-secondary p-4">
        <div className="w-full max-w-md">
          {topBar}
          <div className="card p-8 text-center">
            <div className="mx-auto mb-4 flex h-16 w-16 items-center justify-center rounded-full bg-danger-light">
              <XCircle className="h-8 w-8 text-danger" />
            </div>
            <h2 className="text-lg font-semibold">{t('errors.forbidden')}</h2>
            <p className="mt-2 text-sm text-secondary">{error}</p>
            <button onClick={() => navigate('/login')} className="btn-primary btn-md mt-6">
              {t('errors.goLogin')}
            </button>
          </div>
        </div>
      </div>
    )
  }

  return (
    <div className="flex min-h-screen items-center justify-center bg-surface-secondary p-4">
      <div className="w-full max-w-md">
        {topBar}
        <div className="card p-8">
          <div className="mb-6 text-center">
            <div className="mx-auto flex h-12 w-12 items-center justify-center rounded-xl bg-primary-100 dark:bg-primary-900/50">
              <Church className="h-6 w-6 text-primary-600 dark:text-primary-400" />
            </div>
            <h2 className="mt-3 text-xl font-bold">{t('auth.inviteRegister')}</h2>
            <p className="mt-1 text-sm text-secondary">
              {inviteRole === 'stage_admin'
                ? t('auth.invitedAsStageAdmin')
                : inviteType === 'admin_to_servant_invite'
                  ? t('auth.invitedAsServant')
                  : t('auth.invitedAsMember')}
            </p>
            {(churchName || className || stageName) && (
              <div className="mt-3 rounded-lg bg-primary-50 dark:bg-primary-900/20 p-3 text-sm text-start">
                {churchName && (
                  <p className="text-primary-700 dark:text-primary-300">{t('auth.church')}: {churchName}</p>
                )}
                {className && (
                  <p className="mt-1 text-primary-700 dark:text-primary-300">{t('qr.classLabel')}: {className}</p>
                )}
                {stageName && (
                  <p className="mt-1 text-primary-700 dark:text-primary-300">{t('qr.stageLabel')}: {stageName}</p>
                )}
              </div>
            )}

            <form onSubmit={handleSubmit} className="space-y-4">
              <div>
                <label className="label">{t('auth.name')}</label>
                <input type="text" value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} required aria-label={t('auth.name')} className="input-field" />
              </div>
              <div>
                <label className="label">{t('auth.email')}</label>
                <input type="email" value={form.email} onChange={(e) => setForm({ ...form, email: e.target.value })} required aria-label={t('auth.email')} className="input-field" />
              </div>
              <div className="grid grid-cols-1 gap-4">
                <div>
                  <label className="label">{t('auth.birthday')}</label>
                  <input type="date" value={form.birthday} onChange={(e) => setForm({ ...form, birthday: e.target.value })} required aria-label={t('auth.birthday')} className="input-field" />
                </div>
                <div>
                  <label className="label">{t('auth.phone')}</label>
                  <input type="tel" inputMode="numeric" value={form.phone} onChange={(e) => handlePhoneChange(e.target.value)} onBlur={() => setPhoneError(validatePhone(form.phone))} aria-label={t('auth.phone')} className={`input-field ${phoneError ? 'error' : ''}`} placeholder={t('auth.phonePlaceholder')} autoComplete="tel" />
                  {phoneError && <p className="form-error flex items-center gap-1 mt-1"><span className="text-danger">⚠</span> {phoneError}</p>}
                </div>
              </div>
              <div>
                <label className="label">{t('common.address')}</label>
                <input type="text" value={form.address} onChange={(e) => setForm({ ...form, address: e.target.value })} required aria-label={t('common.address')} className="input-field" />
              </div>
              <div>
                <label className="label">{t('auth.memberAddress')}</label>
                <input type="text" value={form.member_address} onChange={(e) => setForm({ ...form, member_address: e.target.value })} aria-label={t('auth.memberAddress')} className="input-field" placeholder={t('auth.memberAddressPlaceholder')} />
              </div>

              {/* Stage and Class Selection — only for members whose invitation
                  does not pin a class. Servants never need a manual class
                  picker (class-bound servant invites pin the class on the
                  server); stage_admin/stage_secretary invites are stage-scoped. */}
              {inviteRole === 'member' && className === null && (
                <InviteStageClassSelector
                  stages={stages}
                  classes={classes}
                  pinnedStageId={inviteStageId}
                  pinnedStageName={stageName}
                  selectedStageId={selectedStageId}
                  selectedClassId={selectedClassId}
                  onStageChange={setSelectedStageId}
                  onClassChange={setSelectedClassId}
                  disabled={submitting}
                />
              )}

              <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                  <label className="label">{t('auth.password')}</label>
                  <div className="relative">
                    <input type={showPassword ? 'text' : 'password'} value={form.password}
                      onChange={(e) => { setForm({ ...form, password: e.target.value }); setPasswordError('') }} required minLength={8}
                      aria-label={t('auth.password')}
                      className="input-field pr-10" placeholder={t('auth.passwordPlaceholder')} autoComplete="new-password" />
                    <button type="button" onClick={() => setShowPassword(!showPassword)}
                      className="absolute inset-y-0 right-0 flex items-center pr-3 text-muted hover:text-gold-400" tabIndex={-1}>
                      {showPassword ? <EyeOff className="h-5 w-5" /> : <Eye className="h-5 w-5" />}
                    </button>
                  </div>
                  <p className="text-xs text-muted mt-1">{t('auth.passwordMin')}</p>
                </div>
                <div>
                  <label className="label">{t('common.confirm')}</label>
                  <div className="relative">
                    <input type={showConfirmPassword ? 'text' : 'password'} value={form.password_confirmation}
                      onChange={(e) => { setForm({ ...form, password_confirmation: e.target.value }); setPasswordError('') }} required minLength={8}
                      aria-label={t('auth.confirmPassword')}
                      className="input-field pr-10" placeholder={t('auth.confirmPasswordPlaceholder')} autoComplete="new-password" />
                    <button type="button" onClick={() => setShowConfirmPassword(!showConfirmPassword)}
                      className="absolute inset-y-0 right-0 flex items-center pr-3 text-muted hover:text-primary" tabIndex={-1}>
                      {showConfirmPassword ? <EyeOff className="h-5 w-5" /> : <Eye className="h-5 w-5" />}
                    </button>
                  </div>
                  <p className="text-xs text-muted mt-1">{t('auth.passwordMin')}</p>
                </div>
              </div>
              {passwordError && <p className="form-error">{passwordError}</p>}
              {error && (
                <div className="rounded-lg bg-danger-light p-3 text-sm text-danger">{error}</div>
              )}
              <div>
                <label className="label">{t('common.profilePicture')}</label>
                <ImageUpload value={avatar} onChange={setAvatar} />
              </div>
              <button type="submit" disabled={submitting} className="btn-primary btn-md w-full">
                {submitting && <Loader2 className="h-4 w-4 animate-spin" />}
                {submitting ? t('common.saving') : t('auth.register')}
              </button>
              <p className="text-center text-xs text-muted">
                {t('auth.hasAccount')}{' '}
                <button type="button" onClick={() => navigate('/login')}
                  className="font-medium gold-text hover:opacity-80">
                  {t('auth.signIn')}
                </button>
              </p>
            </form>
          </div>
        </div>
      </div>
    </div>
  )
}