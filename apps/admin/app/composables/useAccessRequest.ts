import type { components } from '~/types/api'

/** Asking a seller for support access (#428): the same form on the workspace's header, its Support tab and a ticket. The link comes back once. */
export type AccessLink = { link: string; expires_at: string }
export type TicketDetail = components['schemas']['DeskTicketDetail']

export function useAccessRequest(target: () => { workspace?: string; ticket?: string }, onDone: (ticket?: TicketDetail) => void | Promise<void>) {
  const { t } = useI18n()
  const api = useAdminApi()
  const form = reactive({ mode: 'view' as 'view' | 'act', duration: '1h' as '1h' | '24h' | '7d', message: '', reason: '' })
  const link = ref<AccessLink | null>(null)
  const busy = ref(false)
  const error = ref<string | null>(null)
  const durations = computed(() => (['1h', '24h', '7d'] as const).map((d) => ({ value: d, label: t(`access.durations.${d}`) })))
  const modes = computed(() => (['view', 'act'] as const).map((m) => ({ value: m, label: t(`access.modes.${m}`) })))
  const ready = computed(() => form.reason.trim().length >= 3)

  async function ask() {
    if (!ready.value || busy.value) return
    busy.value = true
    error.value = null
    const { workspace, ticket } = target()
    const body = { mode: form.mode, duration: form.duration, message: form.message.trim() || null, reason: form.reason.trim() }
    try {
      if (ticket) {
        const res = (await adminCall(() => api.POST('/admin/desk/tickets/{ticket}/support-access', { params: { path: { ticket } }, body }))).data
        link.value = { link: res.link, expires_at: res.expires_at }
        await onDone(res.ticket)
      } else {
        link.value = (await adminCall(() => api.POST('/admin/workspaces/{workspace}/support-access/request', { params: { path: { workspace: workspace! } }, body }))).data
        await onDone()
      }
    } catch (e) {
      error.value = e instanceof ApiError ? (Object.values(e.problem.errors ?? {})[0]?.[0] ?? e.problem.detail ?? t('errors.generic')) : t('errors.generic')
    } finally {
      busy.value = false
    }
  }
  async function copy() {
    try {
      await navigator.clipboard.writeText(link.value!.link)
      error.value = null
      useToast().success(t('states.copied'))
    } catch {
      error.value = t('states.copyFailed')
    }
  }
  function again() {
    link.value = null
    error.value = null
    Object.assign(form, { message: '', reason: '' })
  }
  return { form, link, busy, error, durations, modes, ready, ask, copy, again }
}
