import { defineStore } from 'pinia'
import type { components } from '~/types/api'

type Notices = components['schemas']['Announcements']
const DISMISSED_KEY = 'trik.dismissedAnnouncements'

/**
 * What Trik is telling the user (#434): announcements running now for them, and maintenance mode. Loaded with the
 * app and again when they change (the live area `notices`: AppBanners); a write answering 503 `maintenance` turns the banner on at once.
 */
export const useNoticesStore = defineStore('notices', {
  state: () => ({
    announcements: [] as Notices['data'],
    maintenance: null as Notices['maintenance'],
    dismissed: [] as string[],
  }),

  getters: {
    /** Incidents can't be dismissed; the rest can, per announcement. */
    visible: (s) => s.announcements.filter((a) => a.tone === 'incident' || !s.dismissed.includes(a.id)),
  },

  actions: {
    async load(): Promise<void> {
      if (!this.dismissed.length) this.dismissed = JSON.parse(localStorage.getItem(DISMISSED_KEY) ?? '[]') as string[]
      const { data } = await useApi().GET('/announcements')
      if (!data) return
      this.announcements = data.data
      this.maintenance = data.maintenance
      // keep the dismissed list short: only ids still running
      this.dismissed = this.dismissed.filter((id) => data.data.some((a) => a.id === id))
      localStorage.setItem(DISMISSED_KEY, JSON.stringify(this.dismissed))
    },

    dismiss(id: string): void {
      this.dismissed = [...new Set([...this.dismissed, id])]
      localStorage.setItem(DISMISSED_KEY, JSON.stringify(this.dismissed))
    },

    /** From a 503 `maintenance` answer: show the banner now, without waiting for the next load. */
    sawMaintenance(message: { ar?: string | null; en?: string | null } | undefined): void {
      this.maintenance = { message_ar: message?.ar ?? null, message_en: message?.en ?? null, since: this.maintenance?.since ?? null }
    },
  },
})
