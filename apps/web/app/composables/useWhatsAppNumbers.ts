import type { components } from '~/types/api'

type WaNumber = components['schemas']['WhatsAppNumber']
type NumberLimit = components['schemas']['NumberLimitUsage']

const state = () => ({
  numbers: useState<WaNumber[]>('wa-numbers-list', () => []),
  limit: useState<NumberLimit | null>('wa-numbers-limit', () => null),
  owner: useState<string | null>('wa-numbers-ws', () => null),
  loaded: useState<boolean>('wa-numbers-loaded', () => false),
  failed: useState<boolean>('wa-numbers-failed', () => false),
})
const ws = () => useSessionStore().workspaceId

/** Reads the numbers again, for every screen that shows them (useLiveData does when one changed). */
export async function reloadWhatsAppNumbers() {
  const { numbers, limit, owner, loaded, failed } = state()
  const workspace = ws()
  try {
    const res = await call(useApi().GET('/whatsapp/numbers', { params: inWorkspace() }))
    if (workspace !== ws()) return
    numbers.value = res.data ?? []
    limit.value = res.meta?.limit ?? null
    failed.value = false
  } catch {
    if (workspace !== ws()) return
    if (owner.value !== workspace) numbers.value = []
    failed.value = true
  } finally {
    if (workspace === ws()) {
      owner.value = workspace
      loaded.value = true
    }
  }
}

/**
 * The workspace's WhatsApp numbers (#267), shared by Settings › WhatsApp and the inbox (the number filter and the
 * marker on a conversation). Needs `whatsapp.numbers.view`; without it the list stays empty and the controls hide.
 */
export function useWhatsAppNumbers() {
  const { numbers, limit, owner, loaded, failed } = state()
  watch(ws, (id) => {
    if (!id || owner.value === id) return
    numbers.value = []
    limit.value = null
    loaded.value = false
    void reloadWhatsAppNumbers()
  }, { immediate: true })
  /** Connected numbers, the ones a conversation can be on. */
  const active = computed(() => numbers.value.filter((n) => n.status === 'active'))
  const byId = (id?: string | null) => (id ? numbers.value.find((n) => n.id === id) ?? null : null)
  return { numbers, active, limit, loaded, failed, reload: reloadWhatsAppNumbers, byId }
}
