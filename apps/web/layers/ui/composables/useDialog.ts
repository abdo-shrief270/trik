import { onMounted, ref, watch, type Ref } from 'vue'

/**
 * Drives a native <dialog> from a boolean (UiModal, UiSheet). `showModal()` gives us the focus trap, Esc, an inert
 * page behind and focus returning to the opener, for free and in every browser we support.
 * With `dismissible: false` Esc and a click on the backdrop do nothing (a confirm that is still saving).
 */
export function useDialog(open: Ref<boolean>, dismissible: () => boolean = () => true) {
  const dialog = ref<HTMLDialogElement | null>(null)

  // the element is watched too: a dialog that only renders once its content is there (UiFrame's end panel, while the
  // row's details load) opens when it arrives, whichever of the two comes first
  watch([open, dialog], ([v, d]) => {
    if (!d) return
    if (v && !d.open) d.showModal()
    if (!v && d.open) d.close()
  }, { flush: 'post' })
  onMounted(() => {
    if (open.value && dialog.value && !dialog.value.open) dialog.value.showModal()
  })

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
