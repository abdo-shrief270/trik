import type { ShortcutKey } from '~/utils/shortcuts'

/** Whether the shortcuts sheet is open (the Help menu and `?` open it; the layout renders it). */
export const useShortcutsSheet = () => useState('shortcuts-sheet', () => false)

/**
 * Binds single-key shortcuts while the calling page is mounted:
 *
 *   useShortcuts({ j: () => move(1), k: () => move(-1), c: confirmFocused, '/': focusSearch })
 *
 * A handler never runs while someone is typing (inputs, selects, editable text), inside an open dialog, sheet or
 * menu, or with Ctrl / Cmd / Alt held. Return `false` from a handler to let the key through (nothing to act on).
 * Enter is left to the focused button or link. List every binding in SHORTCUT_GROUPS (the `?` sheet).
 */
export function useShortcuts(handlers: Partial<Record<ShortcutKey, (e: KeyboardEvent) => unknown>>, enabled: () => boolean = () => true) {
  function onKey(e: KeyboardEvent) {
    if (e.defaultPrevented || !enabled()) return
    const key = shortcutKey(e)
    if (!key) return
    const target = e.target as HTMLElement | null
    if (isTypingTarget(target) || document.querySelector('dialog[open]')) return
    if (key === 'enter' && ownsEnter(target)) return
    // A held key repeats: only moving (J / K) may repeat, never an action (a held C would confirm one order after another).
    if (e.repeat && key !== 'j' && key !== 'k') return
    const run = handlers[key]
    if (!run) return
    if (run(e) !== false) e.preventDefault()
  }
  onMounted(() => window.addEventListener('keydown', onKey))
  onBeforeUnmount(() => window.removeEventListener('keydown', onKey))
}
