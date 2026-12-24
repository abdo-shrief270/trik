import type { components } from '~/types/api'

export type WhatsNewEntry = components['schemas']['WhatsNewEntry']

/**
 * What is new in Trik (A11, GET /v1/whats-new), written in Trik HQ: the same for every workspace, with what this
 * person has not read yet. Asked when Help is opened and kept for a minute. Nothing published, or no answer: the Help
 * menu leaves the line out. `show()` opens the panel and marks everything read; the dots stay until the next read.
 */
export function useWhatsNew() {
  const session = useSessionStore()
  const open = useState('whats-new-open', () => false)
  const feed = useState<{ user: string | null; at: number; entries: WhatsNewEntry[]; unread: number }>('whats-new', () => ({ user: null, at: 0, entries: [], unread: 0 }))
  const mine = computed(() => feed.value.user !== null && feed.value.user === session.user?.id)

  async function load() {
    const user = session.user?.id ?? null
    if (!user || (mine.value && Date.now() - feed.value.at < 60_000)) return
    try {
      const { data, meta } = await call(useApi().GET('/whats-new'), { quiet401: true })
      if (session.user?.id === user) feed.value = { user, at: Date.now(), entries: data, unread: meta.unread }
    } catch { /* a comfort: Help works without it */ }
  }

  async function show() {
    open.value = true
    if (!feed.value.unread) return
    feed.value = { ...feed.value, unread: 0 }
    // not saved: they are only marked as new once more, the next time
    await call(useApi().POST('/whats-new/seen'), { quiet401: true }).catch(() => {})
  }

  return {
    open, load, show,
    entries: computed(() => (mine.value ? feed.value.entries : [])),
    unread: computed(() => (mine.value ? feed.value.unread : 0)),
  }
}

export const WHATS_NEW_TONE: Record<WhatsNewEntry['kind'], 'info' | 'ok' | 'mute'> = { new: 'info', improved: 'ok', fixed: 'mute' }
