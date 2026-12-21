import { useEffect, useRef, useState, type DragEvent } from 'react'
import { useTranslation } from 'react-i18next'
import { Upload, X } from 'lucide-react'
import { DEFAULT_IMAGE_MAX_BYTES, DEFAULT_IMAGE_TYPES } from '@/lib/imageUploadLimits'

interface Props {
  value: File | string | null
  onChange: (file: File | null) => void
  /** Field label. Defaults to the generic image label. */
  label?: string
  /** Accepted MIME types. Defaults to the storage-driver allow-list. */
  accept?: readonly string[]
  /** Maximum file size in bytes. Defaults to the storage-driver limit. */
  maxBytes?: number
}

const MIME_LABELS: Record<string, string> = {
  'image/jpeg': 'JPG',
  'image/png': 'PNG',
  'image/gif': 'GIF',
  'image/webp': 'WebP',
}

function formatBytes(bytes: number): string {
  const megabytes = bytes / (1024 * 1024)
  return `${Number.isInteger(megabytes) ? megabytes : megabytes.toFixed(1)} MB`
}

export default function ImageUpload({
  value,
  onChange,
  label,
  accept: acceptedTypes = DEFAULT_IMAGE_TYPES,
  maxBytes = DEFAULT_IMAGE_MAX_BYTES,
}: Props) {
  const { t } = useTranslation()
  const inputRef = useRef<HTMLInputElement>(null)
  const [dragging, setDragging] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [objectUrl, setObjectUrl] = useState<string | null>(null)
  const objectUrlRef = useRef<string | null>(null)

  useEffect(() => {
    if (value instanceof File) {
      if (objectUrlRef.current) {
        URL.revokeObjectURL(objectUrlRef.current)
      }
      const url = URL.createObjectURL(value)
      objectUrlRef.current = url
      Promise.resolve().then(() => setObjectUrl(url))
      return () => {
        if (objectUrlRef.current) {
          URL.revokeObjectURL(objectUrlRef.current)
          objectUrlRef.current = null
        }
        Promise.resolve().then(() => setObjectUrl(null))
      }
    } else {
      if (objectUrlRef.current) {
        URL.revokeObjectURL(objectUrlRef.current)
        objectUrlRef.current = null
      }
      Promise.resolve().then(() => setObjectUrl(null))
    }
  }, [value])

  const previewUrl = value instanceof File ? objectUrl : value

  const formatsLabel = acceptedTypes
    .map((mime) => MIME_LABELS[mime] ?? mime)
    .join(', ')

  const openPicker = () => inputRef.current?.click()

  const clearPreview = () => {
    if (objectUrlRef.current) {
      URL.revokeObjectURL(objectUrlRef.current)
      objectUrlRef.current = null
    }
    setObjectUrl(null)
    setError(null)
    onChange(null)
  }

  const handleDrop = (e: DragEvent) => {
    e.preventDefault()
    setDragging(false)
    accept(e.dataTransfer.files[0] ?? null)
  }

  const accept = (file: File | null) => {
    if (!file) return

    if (!acceptedTypes.includes(file.type)) {
      setError(t('events.imageInvalidType', { formats: formatsLabel }))
      return
    }

    if (file.size > maxBytes) {
      setError(t('events.imageTooLarge', { size: formatBytes(maxBytes) }))
      return
    }

    setError(null)
    onChange(file)
  }

  return (
    <div className="min-w-0">
      <label className="label">{label ?? t('events.image')}</label>
      {previewUrl ? (
        <div className="relative overflow-hidden rounded-lg border">
          <button
            type="button"
            onClick={openPicker}
            aria-label={t('common.replace')}
            className="group relative block w-full"
          >
            <img src={previewUrl} alt={t('common.preview')} className="h-32 w-full object-cover" />
            <span className="absolute inset-0 flex items-center justify-center gap-2 bg-black/50 text-sm font-medium text-white opacity-0 transition-opacity group-hover:opacity-100 group-focus-visible:opacity-100">
              <Upload className="h-4 w-4" />
              {t('common.replace')}
            </span>
          </button>
          <button
            type="button"
            onClick={clearPreview}
            aria-label={t('common.remove')}
            className="absolute end-2 top-2 rounded-full bg-black/60 p-1.5 text-white transition-colors hover:bg-black/80"
          >
            <X className="h-4 w-4" />
          </button>
        </div>
      ) : (
        <div
          onDragOver={(e) => { e.preventDefault(); setDragging(true) }}
          onDragLeave={() => setDragging(false)}
          onDrop={handleDrop}
          onClick={openPicker}
          className={`flex cursor-pointer flex-col items-center justify-center rounded-lg border-2 border-dashed p-6 transition-colors ${
            dragging
              ? 'border-primary-500 bg-primary-50'
              : 'border-border hover:border-muted'
          }`}
        >
          <Upload className="mb-2 h-8 w-8 text-muted" />
          <p className="text-sm text-secondary">{t('events.dragDrop')}</p>
          <p className="mt-1 text-xs text-muted">{t('events.imageFormats', { formats: formatsLabel })}</p>
        </div>
      )}
      {error && (
        <p role="alert" className="form-error mt-2 text-sm text-danger">{error}</p>
      )}
      <input
        ref={inputRef}
        type="file"
        accept={acceptedTypes.join(',')}
        className="hidden"
        onChange={(e) => {
          accept(e.target.files?.[0] ?? null)
          // Allow choosing the same file again after removing/replacing it.
          e.target.value = ''
        }}
      />
    </div>
  )
}
