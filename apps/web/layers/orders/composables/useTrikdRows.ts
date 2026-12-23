import { effectScope, type EffectScope } from 'vue'

/**
 * The confirm signature (M6) for a list: one `useTrikd()` per row that is playing. `play(id)` at the press (send the
 * request yourself, at once); the row keeps its Trik'd chip until it has been read, then `onDone(id)` says to take
 * it out of the data. `hold(id, true)` while the pointer is on the row; `fail(id)` when the server says no.
 * With `stay` nothing leaves (an order page, a panel): the chip stays until `fail` or `clear`.
 */
export function useTrikdRows(onDone: (id: string) => void = () => {}, options: { stay?: boolean } = {}) {
  const playing = ref<string[]>([])
  const live = new Map<string, { scope: EffectScope; trikd: ReturnType<typeof useTrikd> }>()
  function drop(id: string) {
    live.get(id)?.scope.stop()
    live.delete(id)
    if (playing.value.includes(id)) playing.value = playing.value.filter((x) => x !== id)
  }
  function play(id: string) {
    drop(id)
    const scope = effectScope(true)
    const trikd = scope.run(() => useTrikd({ stay: options.stay, onDone: () => { drop(id); onDone(id) } }))!
    live.set(id, { scope, trikd })
    playing.value = [...playing.value, id]
    trikd.play()
  }
  const hold = (id: string, on: boolean) => live.get(id)?.trikd.hold(on)
  const clear = () => [...live.keys()].forEach(drop)
  onScopeDispose(clear)
  return { playing, isPlaying: (id: string | undefined) => !!id && playing.value.includes(id), play, fail: drop, hold, clear }
}

const FIRST_KEY = (workspaceId: string) => `trik.first-confirm.${workspaceId}`

/**
 * The one-time moment after the first order a workspace ever confirms (M8): call `celebrate()` after every confirm
 * that went through; it shows once per workspace on this device, and only for the first order.
 */
export function useFirstConfirm() {
  const open = useState('first-confirm', () => false)
  const session = useSessionStore()
  const done = (id: string) => { try { return !!localStorage.getItem(FIRST_KEY(id)) } catch { return true } } // blocked storage: no moment rather than one on every confirm
  const remember = (id: string) => { try { localStorage.setItem(FIRST_KEY(id), new Date().toISOString()) } catch { /* not remembered */ } }
  /**
   * Call after a confirm went through. Asks the board once how many orders are confirmed: exactly one means this was
   * the first ever. Any other answer is remembered too, so a workspace that already confirms is never asked again.
   */
  async function celebrate() {
    const id = session.workspaceId
    if (!id || done(id)) return
    try {
      const counts = (await call(useApi().GET('/orders/board', { params: { ...inWorkspace(), query: { stage: 'confirmed', per_page: 1 } } }))).counts
      if (typeof counts?.confirmed !== 'number' || session.workspaceId !== id) return
      remember(id)
      if (counts.confirmed === 1) open.value = true
    } catch {
      // asked again after the next confirm
    }
  }
  return { open, celebrate }
}
