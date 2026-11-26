import { AlertTriangle } from 'lucide-react'
import { useTranslation } from 'react-i18next'

interface Props {
  /**
   * Short failure label. Pages map the HTTP status to a specific title
   * (e.g. a 403 is not a "Server Error"), so a generic default is only the
   * last resort.
   */
  title?: string
  message?: string
  onRetry?: () => void
}

export default function ErrorState({ title, message, onRetry }: Props) {
  const { t } = useTranslation()

  return (
    <div className="error-state">
      <div className="w-16 h-16 mb-4 text-danger">
        <AlertTriangle className="w-full h-full" />
      </div>
      <p className="text-lg font-semibold mb-1">{title || t('errors.serverError')}</p>
      <p className="text-sm text-secondary max-w-xs">{message || t('errors.serverErrorMessage')}</p>
      {onRetry && (
        <button onClick={onRetry} className="btn-primary btn-md mt-6">
          {t('common.retry')}
        </button>
      )}
    </div>
  )
}
