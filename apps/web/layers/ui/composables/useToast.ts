import { readonly, ref } from 'vue'

export interface ToastAction {
  /** Short verb: "Undo", "Try again". */
  label: string
  onClick: () => void
}

export interface Toast {
  id: number
  tone: 'success' | 'error' | 'info'
  message: string
  action?: ToastAction
}

export interface ToastOptions {
  action?: ToastAction
  /** Milliseconds on screen; 0 keeps it until dismissed. Toasts with an action stay at least 8 s. */
  duration?: number
}

const toasts = ref<Toast[]>([])
/** What the screen reader hears: the latest message, in UiToaster's single live region. */
const announcement = ref('')
let next = 1

/**
 * Short messages in the corner (UiToaster renders them, and screen readers hear them once).
 *
 *   const toast = useToast()
 *   toast.success(t('orders.cancelled'), { action: { label: t('ui.undo'), onClick: restore } })
 */
export function useToast() {
  function show(message: string, tone: Toast['tone'], fallbackMs: number, options: ToastOptions = {}) {
    const id = next++
    const ms = options.duration ?? (options.action ? Math.max(fallbackMs, 8000) : fallbackMs)
    toasts.value = [...toasts.value.slice(-3), { id, tone, message, action: options.action }]
    // A live region only speaks when its text changes: the same message twice in a row ("Saved", "Saved") gets a
    // trailing no-break space the second time, so it is read again and looks the same.
    announcement.value = announcement.value === message ? `${message}\u00A0` : message
    if (ms > 0) setTimeout(() => dismiss(id), ms)
    return id
  }
  function dismiss(id: number) {
    toasts.value = toasts.value.filter((t) => t.id !== id)
  }
  return {
    toasts: readonly(toasts),
    announcement: readonly(announcement),
    success: (m: string, o?: ToastOptions) => show(m, 'success', 5000, o),
    error: (m: string, o?: ToastOptions) => show(m, 'error', 8000, o),
    info: (m: string, o?: ToastOptions) => show(m, 'info', 5000, o),
    dismiss,
  }
}
