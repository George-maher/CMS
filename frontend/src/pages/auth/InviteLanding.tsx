import { fmtDate } from '@/lib/dates'
import { useEffect, useRef, useState } from 'react'
import { useParams, useNavigate } from 'react-router-dom'
import { getInviteDetails, acceptInvite } from '@/api/qr'
import { useAuth } from '@/hooks/useAuth'
import { useTheme } from '@/hooks/useTheme'
import { useTranslation } from 'react-i18next'
import toast from 'react-hot-toast'
import { Church, XCircle, CheckCircle, Loader2, Eye, EyeOff, Sun, Moon } from 'lucide-react'
import LoadingSpinner from '@/components/common/LoadingSpinner'
import InviteStageClassSelector from '@/components/invite/InviteStageClassSelector'
import { roleDashboardPath, roleTranslationKey } from '@/lib/roles'
import { validatePhone as validatePhoneUtil } from '@/lib/phoneValidation'
import {
  buildInviteRegistrationPayload,
  EMPTY_INVITE_REGISTRATION_FORM,
  normalizeInvitePhoneInput,
  validateInviteRegistration,
} from '@/lib/inviteRegistration'
import { logCatch } from '@/lib/debug'
import type { User, UserRole } from '@/types'

type PageState = 'loading' | 'invalid' | 'details' | 'form' | 'success' | 'error'

export default function InviteLanding() {
  const { token } = useParams<{ token: string }>()
  const navigate = useNavigate()
  const { isAuthenticated, register: authRegister, logout } = useAuth()
  const { t } = useTranslation()
  const { theme, toggleTheme, language, setLanguage } = useTheme()

  const [state, setState] = useState<PageState>(() => token ? 'loading' : 'invalid')
  const [details, setDetails] = useState<Awaited<ReturnType<typeof getInviteDetails>> | null>(null)
  const [errorMsg, setErrorMsg] = useState(() => token ? '' : t('auth.noTokenProvided'))
  const [submitting, setSubmitting] = useState(false)
  const [registeredUser, setRegisteredUser] = useState<User | null>(null)
  const [form, setForm] = useState(EMPTY_INVITE_REGISTRATION_FORM)
  const [showPassword, setShowPassword] = useState(false)
  const [showConfirmPassword, setShowConfirmPassword] = useState(false)
  const [passwordError, setPasswordError] = useState('')
  const [phoneError, setPhoneError] = useState('')
  const redirectTimer = useRef<ReturnType<typeof setTimeout> | null>(null)

  // Stage/class selection state
  const [selectedStageId, setSelectedStageId] = useState<number | null>(null)
  const [selectedClassId, setSelectedClassId] = useState<number | null>(null)

  useEffect(() => {
    if (!token) return
    getInviteDetails(token).then((res) => {
      if (res.valid) {
        setDetails(res)
        setState(isAuthenticated ? 'details' : 'form')
      } else if (res.is_expired) { setErrorMsg(t('auth.inviteExpired')); setState('invalid') }
      else if (res.is_used) { setErrorMsg(t('auth.inviteUsed')); setState('invalid') }
      else if (res.is_revoked) { setErrorMsg(t('auth.inviteRevoked')); setState('invalid') }
      // A class binding error is actionable (ask for a new QR), so show the
      // server-authored message instead of a generic "invalid invite".
      else if (res.error_message) { setErrorMsg(res.error_message); setState('invalid') }
      else { setErrorMsg(t('auth.inviteInvalid')); setState('invalid') }
    }).catch((e) => { logCatch('InviteLanding.getDetails', e); setErrorMsg(t('auth.invalidToken')); setState('invalid') })
  }, [token, isAuthenticated, t])

  useEffect(() => () => {
    if (redirectTimer.current) clearTimeout(redirectTimer.current)
  }, [])

  const validateForm = (): boolean => {
    setPasswordError('')
    setPhoneError('')
    setErrorMsg('')

    const { valid, errors } = validateInviteRegistration(form, {
      role: details?.role as UserRole | null | undefined,
      pinnedClassName: details?.class_name,
      selectedClassId,
      selectedStageId,
      t,
    })

    if (errors.password) setPasswordError(errors.password)
    if (errors.phone) setPhoneError(errors.phone)
    if (errors.general) setErrorMsg(errors.general)

    return valid
  }

  const handleAccept = async () => {
    if (!token) return
    setSubmitting(true)
    setErrorMsg('')
    try {
      const result = await acceptInvite(token)
      await logout()
      setRegisteredUser(result.user)
      setState('success')
      redirectTimer.current = setTimeout(() => navigate(roleDashboardPath(result.user.role)), 2000)
    } catch (err: unknown) {
      const axiosErr = err as { response?: { data?: { errors?: Record<string, string[]>; message?: string }; status?: number } }
      if (axiosErr?.response?.status === 401) { setState('form') }
      else {
        const msg = Object.values(axiosErr?.response?.data?.errors || {}).flat().join(', ') ||
          axiosErr?.response?.data?.message || t('auth.failedAccept')
        setErrorMsg(msg); toast.error(msg)
      }
    } finally { setSubmitting(false) }
  }

  const handleRegister = async (e: React.FormEvent) => {
    e.preventDefault()
    if (!token || !validateForm()) return
    setSubmitting(true)
    setErrorMsg('')
    try {
      // Build payload with stage and class selection. The backend ignores
      // these values whenever the invitation already pins them.
      const payload = buildInviteRegistrationPayload(form, token, {
        selectedStageId,
        selectedClassId,
      })

      const createdUser = await authRegister(payload)
      setRegisteredUser(createdUser)
      setState('success')
      redirectTimer.current = setTimeout(() => navigate(roleDashboardPath(createdUser.role)), 2000)
    } catch (err: unknown) {
      logCatch('InviteLanding.submit', err)
      const axiosErr = err as { response?: { data?: { errors?: Record<string, string[]>; message?: string } } }
      const msg = Object.values(axiosErr?.response?.data?.errors || {}).flat().join(', ') ||
        axiosErr?.response?.data?.message || t('auth.registerFailed')
      setErrorMsg(msg); toast.error(msg)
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

  if (state === 'loading') {
    return (
      <div className="flex min-h-screen items-center justify-center bg-surface-secondary p-4">
        <div className="w-full max-w-md">
          {topBar}
          <LoadingSpinner className="py-20" />
        </div>
      </div>
    )
  }

  if (state === 'invalid') {
    return (
      <div className="flex min-h-screen items-center justify-center bg-surface-secondary p-4">
        <div className="w-full max-w-md">
          {topBar}
          <div className="card p-8 text-center">
            <div className="mx-auto mb-4 flex h-16 w-16 items-center justify-center rounded-full bg-danger-light">
              <XCircle className="h-8 w-8 text-danger" />
            </div>
            <h2 className="text-lg font-semibold">{t('errors.forbidden')}</h2>
            <p className="mt-2 text-sm text-secondary">{errorMsg}</p>
            <button onClick={() => navigate('/login')} className="btn-primary btn-md mt-6">
              {t('errors.goLogin')}
            </button>
          </div>
        </div>
      </div>
    )
  }

  if (state === 'success') {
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

  return (
    <div className="flex min-h-screen items-center justify-center bg-surface-secondary p-4">
      <div className="w-full max-w-md">
        {topBar}
        <div className="card p-8">
          <div className="mb-6 text-center">
            <div className="mx-auto flex h-12 w-12 items-center justify-center rounded-xl bg-primary-100 dark:bg-primary-900/50">
              <Church className="h-6 w-6 text-primary-600 dark:text-primary-400" />
            </div>
            <h1 className="mt-3 text-xl font-bold">{t('app.name')}</h1>
            {details && (
              <div className="mt-4 rounded-lg bg-primary-50 dark:bg-primary-900/20 p-4 text-start text-sm">
                <p className="font-medium text-primary-800 dark:text-primary-300">
                  {t('auth.registerViaInvite')} <span className="font-bold">{t(roleTranslationKey(details.role as UserRole))}</span>
                </p>
                {details.creator_name && (
                  <p className="mt-1 text-primary-600 dark:text-primary-400">{t('auth.createdBy')}: {details.creator_name}</p>
                )}
                {details.church_name && (
                  <p className="mt-1 text-primary-600 dark:text-primary-400">
                    {t('auth.church')}: {details.church_name}
                  </p>
                )}
                {details.class_name && (
                  <p className="mt-1 text-primary-600 dark:text-primary-400">
                    {t('qr.classLabel')}: {details.class_name}
                  </p>
                )}
                {details.stage_name && (
                  <p className="mt-1 text-primary-600 dark:text-primary-400">
                    {t('qr.stageLabel')}: {details.stage_name}
                  </p>
                )}
                <p className="mt-2 text-primary-500 dark:text-primary-400 text-xs">
                  {t('auth.inviteLinkExpiry')}
                </p>
                <p className="mt-1 text-primary-500 dark:text-primary-400 text-xs">
                  {t('qr.expiresAt')}: {fmtDate(new Date(details.expires_at))}
                </p>
              </div>
            )}

            {state === 'form' && !isAuthenticated && (
              <form onSubmit={handleRegister} className="space-y-4">
                <div>
                  <label className="label">{t('auth.name')}</label>
                  <input type="text" value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} required aria-label={t('auth.name')} className="input-field" />
                </div>
                <div>
                  <label className="label">{t('auth.email')}</label>
                  <input type="email" value={form.email} onChange={(e) => setForm({ ...form, email: e.target.value })} required aria-label={t('auth.email')} className="input-field" />
                </div>
                <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                  <div>
                    <label className="label">{t('auth.birthday')}</label>
                    <input type="date" value={form.birthday} onChange={(e) => setForm({ ...form, birthday: e.target.value })} required aria-label={t('auth.birthday')} className="input-field" />
                  </div>
                  <div>
                    <label className="label">{t('auth.phone')}</label>
                    <input type="tel" inputMode="numeric" value={form.phone} onChange={(e) => { const digits = normalizeInvitePhoneInput(e.target.value); setForm({ ...form, phone: digits }); setPhoneError(validatePhoneUtil(digits, t)) }} onBlur={() => setPhoneError(validatePhoneUtil(form.phone, t))} required aria-label={t('auth.phone')} className={`input-field ${phoneError ? 'error' : ''}`} placeholder={t('auth.phonePlaceholder')} autoComplete="tel" />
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

                {/* Stage and Class Selection — only when the invitation does
                    not pin a class. A pinned stage is rendered read-only. */}
                {details && details.role === 'member' && details.class_name === null && (
                  <InviteStageClassSelector
                    stages={details.stages ?? []}
                    classes={details.classes ?? []}
                    pinnedStageId={details.stage_id}
                    pinnedStageName={details.stage_name}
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
                {errorMsg && (
                  <div className="rounded-lg bg-danger-light p-3 text-sm text-danger">{errorMsg}</div>
                )}
                <button type="submit" disabled={submitting} className="btn-primary btn-md w-full">
                  {submitting && <Loader2 className="h-4 w-4 animate-spin" />}
                  {submitting ? t('common.saving') : t('auth.register')}
                </button>
                <p className="text-center text-xs text-muted">
                  {t('auth.hasAccount')}{' '}
                  <button type="button" onClick={() => navigate('/login')}
                    className="font-medium text-primary-600 hover:text-primary-700 dark:text-primary-400">
                    {t('auth.signIn')}
                  </button>
                </p>
              </form>
            )}

            {state === 'details' && isAuthenticated && (
              <div className="mt-4 space-y-3">
                {errorMsg && (
                  <div className="rounded-lg bg-danger-light p-3 text-sm text-danger">{errorMsg}</div>
                )}
                <button onClick={handleAccept} disabled={submitting} className="btn-primary btn-md w-full">
                  {submitting && <Loader2 className="h-4 w-4 animate-spin" />}
                  {submitting ? t('common.saving') : t('auth.acceptInvite')}
                </button>
              </div>
            )}
          </div>
        </div>
      </div>
    </div>
  )
}