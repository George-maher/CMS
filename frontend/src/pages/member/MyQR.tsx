import { useEffect, useState } from 'react'
import { useTranslation } from 'react-i18next'
import toast from 'react-hot-toast'
import { useAuth } from '@/hooks/useAuth'
import { regenerateOwnQrToken } from '@/api/users'
import QRCodeLib from 'qrcode'
import LoadingSpinner from '@/components/common/LoadingSpinner'
import { Download, RefreshCw } from 'lucide-react'

/**
 * Member attendance QR.
 *
 * Deliberately a single, compact card: the QR, the token and both actions are
 * visible together at normal browser zoom on every breakpoint, with no fixed
 * heights that could clip content when the viewport is short.
 */
export default function MemberMyQR() {
  const { t } = useTranslation()
  const { user, refreshUser } = useAuth()
  const [qrDataUrl, setQrDataUrl] = useState<string | null>(null)
  const [loading, setLoading] = useState(true)
  const [copied, setCopied] = useState(false)
  const [downloading, setDownloading] = useState(false)
  const [regenerating, setRegenerating] = useState(false)

  useEffect(() => {
    if (user?.attendance_qr_token) {
      QRCodeLib.toDataURL(user.attendance_qr_token, { width: 400, margin: 2, color: { dark: '#1e1e2e', light: '#ffffff' } })
        .then(setQrDataUrl).catch(() => {}).finally(() => setLoading(false))
    } else { Promise.resolve().then(() => setLoading(false)) }
  }, [user])

  const handleCopy = () => {
    if (user?.attendance_qr_token) {
      navigator.clipboard.writeText(user.attendance_qr_token)
      setCopied(true); setTimeout(() => setCopied(false), 2000)
      toast.success(t('common.copied'))
    }
  }

  const handleRegenerate = async () => {
    if (!window.confirm(t('qr.regenerateConfirm'))) return
    setRegenerating(true)
    try {
      await regenerateOwnQrToken()
      await refreshUser()
      setQrDataUrl(null)
      toast.success(t('qr.regenerateToken'))
    } catch { toast.error(t('qr.failedRegenerate')) }
    finally { setRegenerating(false) }
  }

  const handleDownload = async () => {
    if (!qrDataUrl) return
    setDownloading(true)
    try {
      const link = document.createElement('a')
      link.download = `attendance-qr-${user?.name?.replace(/\s+/g, '-').toLowerCase() || 'member'}.png`
      link.href = qrDataUrl
      link.click()
    } finally { setDownloading(false) }
  }

  if (loading) return <LoadingSpinner className="py-20" />

  if (!user?.attendance_qr_token) {
    return (
      <div className="mx-auto w-full max-w-2xl">
        <div className="card p-5 sm:p-6">
          <h2 className="text-lg font-semibold">{t('qr.myQRCode')}</h2>
          <p className="mt-1 text-sm text-secondary">{t('qr.qrDescriptionLong')}</p>
          <p className="mt-4 text-sm text-muted">{t('qr.noToken')}</p>
          <button onClick={handleRegenerate} disabled={regenerating}
            className="btn-primary btn-md mt-4 w-full sm:w-auto">
            <RefreshCw className={`h-4 w-4 ${regenerating ? 'animate-spin' : ''}`} />
            {regenerating ? t('common.loading') : t('qr.generateToken')}
          </button>
        </div>
      </div>
    )
  }

  return (
    <div className="mx-auto w-full max-w-2xl">
      <div className="card p-4 sm:p-5">
        <div className="flex flex-col gap-4 sm:flex-row sm:items-start sm:gap-5">
          {/* QR — fixed footprint, never taller than its own card */}
          <div className="flex shrink-0 flex-col items-center gap-2 sm:w-56">
            <div className="flex w-full items-center justify-center rounded-xl bg-white p-2 shadow-sm">
              {qrDataUrl ? (
                <img
                  src={qrDataUrl}
                  alt={t('common.qrCode')}
                  className="h-44 w-44 max-w-full sm:h-52 sm:w-52"
                />
              ) : (
                <div className="flex h-44 w-44 max-w-full items-center justify-center rounded-lg bg-surface-secondary p-2 text-center sm:h-52 sm:w-52">
                  <p className="text-xs text-muted">{t('qr.failedGenerate')}</p>
                </div>
              )}
            </div>
            <p className="text-center text-xs text-muted">{t('qr.scanWithServant')}</p>
          </div>

          {/* Details + actions */}
          <div className="min-w-0 flex-1 space-y-3">
            <div>
              <h2 className="text-lg font-semibold">{t('qr.myQRCode')}</h2>
              <p className="mt-1 text-sm text-secondary">{t('qr.qrDescriptionLong')}</p>
            </div>

            <div>
              <h3 className="mb-1.5 text-xs font-semibold uppercase tracking-wider text-secondary">
                {t('qr.shareToken')}
              </h3>
              <div className="flex items-center gap-2 rounded-lg bg-surface-secondary px-3 py-2">
                <code className="min-w-0 flex-1 truncate font-mono text-xs text-secondary sm:text-sm">
                  {user.attendance_qr_token}
                </code>
                <button onClick={handleCopy}
                  className="btn-primary btn-sm shrink-0">
                  {copied ? t('common.copied') : t('common.copy')}
                </button>
              </div>
            </div>

            <div className="grid grid-cols-1 gap-2 sm:grid-cols-2">
              <button onClick={handleDownload} disabled={downloading || !qrDataUrl}
                className="btn-secondary btn-md w-full">
                <Download className="h-4 w-4" />
                <span className="truncate">{downloading ? t('common.loading') : t('qr.downloadQR')}</span>
              </button>
              <button onClick={handleRegenerate} disabled={regenerating}
                className="btn-danger btn-md w-full">
                <RefreshCw className={`h-4 w-4 shrink-0 ${regenerating ? 'animate-spin' : ''}`} />
                <span className="truncate">{regenerating ? t('common.loading') : t('qr.regenerateToken')}</span>
              </button>
            </div>
          </div>
        </div>
      </div>
    </div>
  )
}
