import { useEffect, useRef, useState, type DragEvent } from 'react'
import { useTranslation } from 'react-i18next'
import { Upload, X } from 'lucide-react'

interface Props {
  value: File | string | null
  onChange: (file: File | null) => void
}

/**
 * Mirrors the backend allow-list (config/supabase-storage.php → image_types)
 * and the 5120 KB limit enforced by the storage drivers. Checking here gives
 * an immediate, localised message instead of a failed round-trip; the server
 * still validates the same rules.
 */
const ALLOWED_IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp']
const MAX_IMAGE_BYTES = 5 * 1024 * 1024

export default function ImageUpload({ value, onChange }: Props) {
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

  const handleDrop = (e: DragEvent) => {
    e.preventDefault()
    setDragging(false)
    accept(e.dataTransfer.files[0] ?? null)
  }

  const accept = (file: File | null) => {
    if (!file) return

    if (!ALLOWED_IMAGE_TYPES.includes(file.type)) {
      setError(t('events.imageInvalidType'))
      return
    }

    if (file.size > MAX_IMAGE_BYTES) {
      setError(t('events.imageTooLarge'))
      return
    }

    setError(null)
    onChange(file)
  }

  return (
    <div>
      <label className="label">{t('events.image')}</label>
      {previewUrl ? (
        <div className="relative rounded-lg overflow-hidden border">
          <img src={previewUrl} alt={t('common.preview')} className="w-full h-32 object-cover" />
          <button
            type="button"
            onClick={() => { if (objectUrlRef.current) { URL.revokeObjectURL(objectUrlRef.current); objectUrlRef.current = null; setObjectUrl(null) }; onChange(null) }}
            className="absolute top-2 right-2 rounded-full bg-black/60 p-1.5 text-white hover:bg-black/80 transition-colors"
          >
            <X className="h-4 w-4" />
          </button>
        </div>
      ) : (
        <div
          onDragOver={(e) => { e.preventDefault(); setDragging(true) }}
          onDragLeave={() => setDragging(false)}
          onDrop={handleDrop}
          onClick={() => inputRef.current?.click()}
          className={`flex cursor-pointer flex-col items-center justify-center rounded-lg border-2 border-dashed p-6 transition-colors ${
            dragging
              ? 'border-primary-500 bg-primary-50 dark:bg-primary-900/20'
              : 'border-border hover:border-muted'
          }`}
        >
          <Upload className="mb-2 h-8 w-8 text-muted" />
          <p className="text-sm text-secondary">{t('events.dragDrop')}</p>
          <p className="mt-1 text-xs text-muted">{t('events.imageFormats')}</p>
        </div>
      )}
      {error && (
        <p role="alert" className="form-error mt-2 text-sm text-danger">{error}</p>
      )}
      <input
        ref={inputRef}
        type="file"
        accept={ALLOWED_IMAGE_TYPES.join(',')}
        className="hidden"
        onChange={(e) => accept(e.target.files?.[0] ?? null)}
      />
    </div>
  )
}
