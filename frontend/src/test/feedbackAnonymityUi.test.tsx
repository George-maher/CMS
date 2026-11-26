/**
 * Feedback anonymity UI contract.
 *
 * The backend is the security boundary and already nulls an anonymous sender
 * for servants. These tests pin the UI half: even if a payload still carried
 * the sender (a stale cache, a proxy, a future regression), a servant must not
 * render it. A Stage Admin may see the sender card because their list is
 * already filtered to their own stage server-side.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react'

const { api, auth } = vi.hoisted(() => ({
  api: {
    listFeedback: vi.fn(),
    resolveFeedback: vi.fn(),
    replyToFeedback: vi.fn(),
    getFeedback: vi.fn(),
  },
  auth: { role: 'servant' as 'servant' | 'stage_admin' | 'admin' },
}))

vi.mock('react-i18next', () => ({
  initReactI18next: { type: '3rdParty', init: () => {} },
  useTranslation: () => ({ t: (key: string) => key }),
}))
vi.mock('@/hooks/useAuth', () => ({
  useAuth: () => ({
    user: { id: 99, name: 'Actor', role: auth.role, church_id: 1, stage_id: 1 },
  }),
}))
vi.mock('@/hooks/useTheme', () => ({
  useTheme: () => ({
    dir: 'ltr',
    theme: 'light',
    toggleTheme: vi.fn(),
    language: 'en',
    setLanguage: vi.fn(),
  }),
}))
vi.mock('@/api/feedback', () => ({
  listFeedback: api.listFeedback,
  resolveFeedback: api.resolveFeedback,
  replyToFeedback: api.replyToFeedback,
  getFeedback: api.getFeedback,
}))
vi.mock('react-hot-toast', () => ({
  default: { success: vi.fn(), error: vi.fn() },
}))

const FeedbackManagement = (await import('@/pages/FeedbackManagement')).default

const anonymousFeedback = {
  id: 1,
  message: 'A complaint from a member.',
  category: null,
  category_label: null,
  is_resolved: false,
  has_new_reply: false,
  is_anonymous: true,
  // Hostile payload: a servant must ignore these even if they are present.
  user: { id: 7, name: 'Secret Sender' },
  sender: {
    id: 7,
    name: 'Secret Sender',
    phone: '01000000000',
    class_id: 3,
    class_name: 'Class A',
    stage_name: 'Stage A',
  },
  is_anonymous_to_servants: true,
  replies: [],
  created_at: '2026-01-01T00:00:00Z',
  updated_at: '2026-01-01T00:00:00Z',
}

beforeEach(() => {
  api.listFeedback.mockResolvedValue({
    data: [anonymousFeedback],
    meta: { current_page: 1, last_page: 1, per_page: 15, total: 1 },
    unresolved_count: 1,
  })
  api.getFeedback.mockResolvedValue(anonymousFeedback)
  api.resolveFeedback.mockResolvedValue(undefined)
  api.replyToFeedback.mockResolvedValue(undefined)
})

afterEach(() => {
  cleanup()
  vi.clearAllMocks()
})

describe('FeedbackManagement anonymity', () => {
  it('never renders an anonymous sender to a servant, even with a hostile payload', async () => {
    auth.role = 'servant'
    render(<FeedbackManagement />)

    await waitFor(() => expect(api.listFeedback).toHaveBeenCalled())
    await waitFor(() => expect(screen.getAllByText('A complaint from a member.').length).toBeGreaterThan(0))
    expect(screen.queryAllByText('Secret Sender')).toHaveLength(0)

    fireEvent.click(screen.getAllByLabelText('common.view')[0]!)
    await waitFor(() => expect(api.getFeedback).toHaveBeenCalledWith(1))

    expect(screen.queryAllByText('Secret Sender')).toHaveLength(0)
    expect(screen.queryByText('feedback.senderInfo')).toBeNull()
  })

  it('shows the sender card to a Stage Admin reviewing their own stage', async () => {
    auth.role = 'stage_admin'
    render(<FeedbackManagement />)

    await waitFor(() => expect(api.listFeedback).toHaveBeenCalled())
    await waitFor(() => expect(screen.getAllByText('Secret Sender').length).toBeGreaterThan(0))

    fireEvent.click(screen.getAllByLabelText('common.view')[0]!)
    await waitFor(() => expect(api.getFeedback).toHaveBeenCalledWith(1))

    await waitFor(() => expect(screen.getByText('feedback.senderInfo')).toBeTruthy())
    expect(screen.getAllByText('Secret Sender').length).toBeGreaterThan(0)
    expect(screen.getAllByText('Class A — Stage A').length).toBeGreaterThan(0)
  })
})
