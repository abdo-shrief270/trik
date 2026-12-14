import { readonly, ref } from 'vue'

export interface ConfirmOptions {
  title: string
  /** One or two sentences: what happens, and whether it can be undone. */
  body?: string
  /** The confirm button's text: say the action ("Delete order"), not "OK". Defaults to ui.confirm.ok. */
  confirmLabel?: string
  cancelLabel?: string
  /** `danger` for anything destructive: red button, and Cancel gets the initial focus. */
  tone?: 'primary' | 'danger'
}

interface Pending extends ConfirmOptions { id: number; resolve: (ok: boolean) => void }

const queue = ref<Pending[]>([])
let next = 1

/**
 * A promise-based confirmation (replaces window.confirm and one-off cancel modals):
 *
 *   const confirm = useConfirm()
 *   if (await confirm({ title: t('x.deleteTitle'), body: t('x.deleteBody'), confirmLabel: t('x.delete'), tone: 'danger' })) { … }
 *
 * `<UiConfirmDialog />` (mounted once in app.vue) shows the first request in the queue; a second request waits.
 */
export function useConfirm() {
  return (options: ConfirmOptions): Promise<boolean> =>
    new Promise<boolean>((resolve) => {
      queue.value = [...queue.value, { ...options, id: next++, resolve }]
    })
}

/** For UiConfirmDialog (and tests): the request on screen and how to answer it. */
export function useConfirmQueue() {
  function settle(ok: boolean) {
    const [head, ...rest] = queue.value
    if (!head) return
    queue.value = rest
    head.resolve(ok)
  }
  return { queue: readonly(queue), settle }
}
