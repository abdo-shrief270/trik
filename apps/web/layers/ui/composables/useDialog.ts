import { onBeforeUnmount, onMounted, ref, watch, type Ref } from 'vue'

const FOCUSABLE = 'a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])'

/**
 * Content that arrives after the dialog opened (a panel whose details load) takes the keyboard. `showModal()` only looks
 * once: with nothing to focus yet it leaves the focus on the dialog itself, and Tab would start from nowhere. Someone who
 * is already on a control in the dialog is never moved, nor someone who left it (a press on plain text, to select it): only
 * while nothing had the focus yet, or when the control that had it went away. Returns the clean-up.
 */
function focusWhenReady(d: HTMLDialogElement): () => void {
  if (typeof MutationObserver !== 'function') return () => {}
  const lost = () => { const at = d.ownerDocument.activeElement; return !at || at === d || at === d.ownerDocument.body }
  let last: Element | null = null
  const onFocus = (e: FocusEvent) => { if (e.target !== d) last = e.target as Element }
  const take = () => {
    if (!d.open || !lost() || last?.isConnected) return
    const target = d.querySelector<HTMLElement>('[autofocus]') ?? d.querySelector<HTMLElement>(FOCUSABLE)
    target?.focus()
  }
  const observer = new MutationObserver(take)
  observer.observe(d, { childList: true, subtree: true })
  d.addEventListener('focusin', onFocus)
  const now = d.ownerDocument.activeElement
  if (now && now !== d && d.contains(now)) last = now // showModal() found one
  take()
  return () => {
    observer.disconnect()
    d.removeEventListener('focusin', onFocus)
  }
}

/**
 * Drives a native <dialog> from a boolean (UiModal, UiSheet). `showModal()` gives us the focus trap, Esc, an inert
 * page behind and focus returning to the opener, for free and in every browser we support.
 * With `dismissible: false` Esc and a click on the backdrop do nothing (a confirm that is still saving).
 */
export function useDialog(open: Ref<boolean>, dismissible: () => boolean = () => true) {
  const dialog = ref<HTMLDialogElement | null>(null)
  let stopWatching: (() => void) | null = null

  // the element is watched too: a dialog that only renders once its content is there (UiFrame's end panel, while the
  // row's details load) opens when it arrives, whichever of the two comes first
  watch([open, dialog], ([v, d]) => {
    if (!d) return
    if (v && !d.open) d.showModal()
    if (!v && d.open) d.close()
    stopWatching?.()
    stopWatching = v ? focusWhenReady(d) : null
  }, { flush: 'post' })
  onMounted(() => {
    if (!open.value || !dialog.value || dialog.value.open) return
    dialog.value.showModal()
    stopWatching ??= focusWhenReady(dialog.value)
  })

  onBeforeUnmount(() => stopWatching?.())

  return {
    dialog,
    /** <dialog @close>: the browser closed it (Esc, form method=dialog). */
    onClose: () => { open.value = false },
    /** <dialog @cancel>: Esc was pressed. */
    onCancel: (e: Event) => { if (!dismissible()) e.preventDefault() },
    /** <dialog @click>: only a click on the backdrop itself (the dialog element) closes. */
    onBackdrop: (e: MouseEvent) => { if (dismissible() && e.target === dialog.value) open.value = false },
  }
}
