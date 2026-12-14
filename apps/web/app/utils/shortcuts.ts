/**
 * Keyboard shortcuts for the screens sellers work in all day (the board and the inbox). Pure parts, tested in
 * tests/unit/shortcuts.spec.ts; `useShortcuts()` (app/composables) wires them to the window.
 *
 * Keys are matched by their physical position (`KeyboardEvent.code`), so J is J with an Arabic keyboard layout too
 * (where the same key types "ت"); `?` is Shift + the slash key in both layouts.
 */
export type ShortcutKey = 'j' | 'k' | 'c' | 'x' | 'o' | 'r' | 'n' | 'm' | 's' | 't' | 'e' | 'p' | 'enter' | '/' | '?'

const BY_CODE: Record<string, ShortcutKey> = { KeyJ: 'j', KeyK: 'k', KeyC: 'c', KeyX: 'x', KeyO: 'o', KeyR: 'r', KeyN: 'n', KeyM: 'm', KeyS: 's', KeyT: 't', KeyE: 'e', KeyP: 'p', Enter: 'enter', NumpadEnter: 'enter' }

export interface KeyLike { code?: string; key?: string; shiftKey?: boolean; ctrlKey?: boolean; metaKey?: boolean; altKey?: boolean; isComposing?: boolean; repeat?: boolean }

/** The shortcut a key press stands for, or null (a modifier is held, text is being composed, or the key is not ours). */
export function shortcutKey(e: KeyLike): ShortcutKey | null {
  if (e.ctrlKey || e.metaKey || e.altKey || e.isComposing) return null
  if (e.code === 'Slash' || (!e.code && (e.key === '/' || e.key === '?'))) return e.shiftKey || e.key === '?' ? '?' : '/'
  if (e.shiftKey) return null
  const k = BY_CODE[e.code ?? '']
  if (k) return k
  // No `code` (some virtual keyboards and tests): fall back to the letter.
  const letter = !e.code && e.key ? e.key.toLowerCase() : ''
  return letter === 'enter' ? 'enter' : (['j', 'k', 'c', 'x', 'o', 'r', 'n', 'm', 's', 't', 'e', 'p'] as const).find((x) => x === letter) ?? null
}

/**
 * Ctrl / Cmd + 1…9: the position of the workspace to switch to (0-based), or null. Matched by the key's position,
 * so it works with an Arabic layout (where the digit row may type ١٢٣). Never with Alt or Shift, never while
 * text is being composed, and never on a held key.
 */
export function workspaceShortcut(e: KeyLike): number | null {
  if (!(e.ctrlKey || e.metaKey) || e.altKey || e.shiftKey || e.isComposing || e.repeat) return null
  const digit = /^(?:Digit|Numpad)([1-9])$/.exec(e.code ?? '')?.[1] ?? (!e.code && /^[1-9]$/.test(e.key ?? '') ? e.key : undefined)
  return digit ? Number(digit) - 1 : null
}

export interface TargetLike { tagName?: string; isContentEditable?: boolean; type?: string; getAttribute?: (name: string) => string | null; closest?: (selector: string) => unknown }

const TEXT_ROLES = new Set(['textbox', 'searchbox', 'combobox', 'spinbutton', 'slider', 'listbox', 'menu', 'menuitem', 'tab', 'switch', 'radio'])
/** Input types that take no typing: a shortcut letter is safe there, Enter is not (it presses the control). */
const BUTTON_INPUTS = new Set(['checkbox', 'radio', 'button', 'submit', 'reset'])

/**
 * Whether a key press belongs to what has focus (so no shortcut fires): a field someone is typing in, a select, an
 * editable region, a menu, or anything inside an open dialog or sheet.
 */
export function isTypingTarget(el: TargetLike | null | undefined): boolean {
  if (!el) return false
  const tag = (el.tagName ?? '').toUpperCase()
  if (tag === 'TEXTAREA' || tag === 'SELECT') return true
  if (tag === 'INPUT') return !BUTTON_INPUTS.has((el.type ?? 'text').toLowerCase())
  if (el.isContentEditable) return true
  if (TEXT_ROLES.has(el.getAttribute?.('role') ?? '')) return true
  return !!el.closest?.('dialog[open], [role="dialog"], [role="menu"], [contenteditable="true"]')
}

/** Enter on a button, link or checkbox presses it: the shortcut layer must leave it alone. */
export function ownsEnter(el: TargetLike | null | undefined): boolean {
  const tag = (el?.tagName ?? '').toUpperCase()
  return tag === 'BUTTON' || tag === 'A' || tag === 'INPUT' || tag === 'SUMMARY' || el?.getAttribute?.('role') === 'button'
}

/** The row to move to with j / k: clamped at both ends; from "nothing focused" j goes to the first row and k to the last. */
export function moveIndex(current: number, count: number, delta: 1 | -1): number {
  if (count <= 0) return -1
  if (current < 0 || current >= count) return delta === 1 ? 0 : count - 1
  return Math.max(0, Math.min(count - 1, current + delta))
}

/** After a row left the list (confirmed, cancelled): the row that takes its place, or the new last one. */
export function indexAfterRemoval(removed: number, countAfter: number): number {
  return countAfter <= 0 ? -1 : Math.min(Math.max(removed, 0), countAfter - 1)
}

export interface ShortcutGroup { id: 'general' | 'board' | 'inbox'; items: { id: string; keys: string[] }[] }

/** What the shortcuts sheet lists (labels: i18n `shortcuts.<group>.<id>`). Keep in step with the pages that bind them. */
export const SHORTCUT_GROUPS: ShortcutGroup[] = [
  { id: 'general', items: [{ id: 'help', keys: ['?'] }, { id: 'close', keys: ['Esc'] }, { id: 'workspace', keys: ['Ctrl / ⌘', '1…9'] }] },
  {
    id: 'board',
    items: [
      { id: 'move', keys: ['J', 'K'] },
      { id: 'open', keys: ['Enter'] },
      { id: 'confirm', keys: ['C'] },
      { id: 'select', keys: ['X'] },
      { id: 'filters', keys: ['/'] },
    ],
  },
  {
    id: 'inbox',
    items: [
      { id: 'move', keys: ['J', 'K'] },
      { id: 'open', keys: ['Enter'] },
      { id: 'reply', keys: ['R'] },
      { id: 'note', keys: ['M'] },
      { id: 'newOrder', keys: ['N'] },
      { id: 'close', keys: ['E'] },
      { id: 'snooze', keys: ['S'] },
      { id: 'tag', keys: ['T'] },
      { id: 'priority', keys: ['P'] },
      { id: 'select', keys: ['X'] },
      { id: 'search', keys: ['/'] },
      { id: 'quickReply', keys: ['/…'] },
    ],
  },
]
