/**
 * ImageUpload contract for Activity (Event) images.
 *
 * The backend rejects unsupported formats and oversized files with a
 * localised 422. The picker mirrors those rules so the user gets the same
 * message immediately, in the active language, instead of a failed upload
 * that silently leaves the form without an image.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { cleanup, fireEvent, render, screen } from '@testing-library/react'
import ImageUpload from '@/components/common/ImageUpload'
import { PROFILE_IMAGE_MAX_BYTES, PROFILE_IMAGE_TYPES } from '@/lib/imageUploadLimits'

vi.mock('react-i18next', () => ({
  initReactI18next: { type: '3rdParty', init: () => {} },
  useTranslation: () => ({
    // Returning the key keeps these assertions language-agnostic while
    // proving the component resolves a translation key rather than
    // hard-coding English text. Both languages define the key.
    t: (key: string, fallback?: unknown) => (typeof fallback === 'string' ? fallback : key),
    i18n: { language: 'en', changeLanguage: vi.fn() },
  }),
}))

function fileInput(container: HTMLElement): HTMLInputElement {
  const input = container.querySelector('input[type="file"]')
  if (input === null) throw new Error('file input not rendered')
  return input as HTMLInputElement
}

describe('ImageUpload', () => {
  beforeEach(() => {
    // jsdom does not implement object URLs; the preview path needs them.
    Object.defineProperty(URL, 'createObjectURL', { value: vi.fn(() => 'blob:preview'), configurable: true })
    Object.defineProperty(URL, 'revokeObjectURL', { value: vi.fn(), configurable: true })
  })

  afterEach(() => {
    cleanup()
    vi.clearAllMocks()
  })

  it('accepts a supported image and does not report an error', () => {
    const onChange = vi.fn()
    const { container } = render(<ImageUpload value={null} onChange={onChange} />)

    const file = new File(['bytes'], 'activity.png', { type: 'image/png' })
    fireEvent.change(fileInput(container), { target: { files: [file] } })

    expect(onChange).toHaveBeenCalledWith(file)
    expect(screen.queryByRole('alert')).toBeNull()
  })

  it('rejects an unsupported format with a translated, visible message', () => {
    const onChange = vi.fn()
    const { container } = render(<ImageUpload value={null} onChange={onChange} />)

    const file = new File(['bytes'], 'activity.avif', { type: 'image/avif' })
    fireEvent.change(fileInput(container), { target: { files: [file] } })

    expect(onChange).not.toHaveBeenCalled()
    expect(screen.getByRole('alert').textContent).toBe('events.imageInvalidType')
  })

  it('rejects an image above the 5 MB limit with a translated, visible message', () => {
    const onChange = vi.fn()
    const { container } = render(<ImageUpload value={null} onChange={onChange} />)

    const tooBig = new File([new Uint8Array(5 * 1024 * 1024 + 1)], 'huge.png', { type: 'image/png' })
    fireEvent.change(fileInput(container), { target: { files: [tooBig] } })

    expect(onChange).not.toHaveBeenCalled()
    expect(screen.getByRole('alert').textContent).toBe('events.imageTooLarge')
  })

  it('applies the stricter profile-photo rules when configured', () => {
    const onChange = vi.fn()
    const { container } = render(
      <ImageUpload
        value={null}
        onChange={onChange}
        accept={PROFILE_IMAGE_TYPES}
        maxBytes={PROFILE_IMAGE_MAX_BYTES}
      />,
    )

    // 3 MB PNG is valid for activity images (5 MB) but above RegisterRequest's
    // 2 MB limit.
    const tooBig = new File([new Uint8Array(3 * 1024 * 1024)], 'big.png', { type: 'image/png' })
    fireEvent.change(fileInput(container), { target: { files: [tooBig] } })
    expect(onChange).not.toHaveBeenCalled()
    expect(screen.getByRole('alert').textContent).toBe('events.imageTooLarge')

    // GIF is in the storage allow-list but RegisterRequest rejects it.
    const gif = new File(['gif'], 'photo.gif', { type: 'image/gif' })
    fireEvent.change(fileInput(container), { target: { files: [gif] } })
    expect(onChange).not.toHaveBeenCalled()
    expect(screen.getByRole('alert').textContent).toBe('events.imageInvalidType')

    // A 1 MB PNG is within both the type and size rules.
    const ok = new File([new Uint8Array(1024 * 1024)], 'ok.png', { type: 'image/png' })
    fireEvent.change(fileInput(container), { target: { files: [ok] } })
    expect(onChange).toHaveBeenCalledWith(ok)
    expect(screen.queryByRole('alert')).toBeNull()
  })
})
