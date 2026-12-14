import { describe, expect, it } from 'vitest'
import { SHORTCUT_GROUPS, indexAfterRemoval, isTypingTarget, moveIndex, ownsEnter, shortcutKey, workspaceShortcut } from '../../app/utils/shortcuts'
import ar from '../../i18n/locales/ar.json'
import en from '../../i18n/locales/en.json'

describe('workspaceShortcut (Ctrl / Cmd + 1…9, #369)', () => {
  it('reads the digit by its position, so an Arabic layout works too', () => {
    expect(workspaceShortcut({ code: 'Digit1', key: '1', ctrlKey: true })).toBe(0)
    expect(workspaceShortcut({ code: 'Digit3', key: '٣', metaKey: true })).toBe(2)
    expect(workspaceShortcut({ code: 'Digit9', key: '9', ctrlKey: true })).toBe(8)
    expect(workspaceShortcut({ code: 'Numpad2', key: '2', ctrlKey: true })).toBe(1)
    expect(workspaceShortcut({ key: '4', ctrlKey: true })).toBe(3) // no `code` (some virtual keyboards)
  })

  it('needs Ctrl or Cmd alone, and is not for 0, letters, a held key or text being composed', () => {
    expect(workspaceShortcut({ code: 'Digit1', key: '1' })).toBeNull()
    expect(workspaceShortcut({ code: 'Digit1', key: '1', ctrlKey: true, altKey: true })).toBeNull()
    expect(workspaceShortcut({ code: 'Digit1', key: '!', ctrlKey: true, shiftKey: true })).toBeNull()
    expect(workspaceShortcut({ code: 'Digit0', key: '0', ctrlKey: true })).toBeNull()
    expect(workspaceShortcut({ code: 'KeyJ', key: 'j', ctrlKey: true })).toBeNull()
    expect(workspaceShortcut({ code: 'Digit2', key: '2', ctrlKey: true, repeat: true })).toBeNull()
    expect(workspaceShortcut({ code: 'Digit2', key: '2', metaKey: true, isComposing: true })).toBeNull()
  })

  it('is left alone while someone types in a field (the layout checks isTypingTarget)', () => {
    expect(isTypingTarget({ tagName: 'INPUT', type: 'text' })).toBe(true)
    expect(isTypingTarget({ tagName: 'TEXTAREA' })).toBe(true)
    expect(isTypingTarget({ tagName: 'BUTTON' })).toBe(false)
  })
})

describe('shortcutKey', () => {
  it('reads keys by their position, so an Arabic layout works too', () => {
    expect(shortcutKey({ code: 'KeyJ', key: 'j' })).toBe('j')
    expect(shortcutKey({ code: 'KeyJ', key: 'ت' })).toBe('j')
    expect(shortcutKey({ code: 'KeyK', key: 'ن' })).toBe('k')
    expect(shortcutKey({ code: 'KeyC', key: 'ؤ' })).toBe('c')
    expect(shortcutKey({ code: 'KeyX', key: 'ء' })).toBe('x')
    expect(shortcutKey({ code: 'Enter', key: 'Enter' })).toBe('enter')
  })

  it('tells / from ? by Shift', () => {
    expect(shortcutKey({ code: 'Slash', key: '/' })).toBe('/')
    expect(shortcutKey({ code: 'Slash', key: '?', shiftKey: true })).toBe('?')
    expect(shortcutKey({ code: 'Slash', key: '؟', shiftKey: true })).toBe('?')
    expect(shortcutKey({ key: '?' })).toBe('?')
  })

  it('ignores presses with a modifier, text being composed, and other keys', () => {
    expect(shortcutKey({ code: 'KeyC', key: 'c', ctrlKey: true })).toBeNull() // copy
    expect(shortcutKey({ code: 'KeyC', key: 'c', metaKey: true })).toBeNull()
    expect(shortcutKey({ code: 'KeyK', key: 'k', altKey: true })).toBeNull()
    expect(shortcutKey({ code: 'KeyJ', key: 'J', shiftKey: true })).toBeNull()
    expect(shortcutKey({ code: 'KeyJ', key: 'j', isComposing: true })).toBeNull()
    expect(shortcutKey({ code: 'KeyQ', key: 'q' })).toBeNull()
    expect(shortcutKey({ code: 'Escape', key: 'Escape' })).toBeNull()
  })
})

describe('isTypingTarget', () => {
  const el = (tagName: string, extra: Record<string, unknown> = {}) => ({ tagName, getAttribute: (n: string) => (extra[n] as string | undefined) ?? null, closest: () => extra.inside ?? null, ...extra })

  it('never fires inside fields', () => {
    expect(isTypingTarget(el('INPUT', { type: 'text' }))).toBe(true)
    expect(isTypingTarget(el('INPUT', { type: 'search' }))).toBe(true)
    expect(isTypingTarget(el('INPUT'))).toBe(true)
    expect(isTypingTarget(el('TEXTAREA'))).toBe(true)
    expect(isTypingTarget(el('SELECT'))).toBe(true)
    expect(isTypingTarget(el('DIV', { isContentEditable: true }))).toBe(true)
    expect(isTypingTarget(el('DIV', { role: 'textbox' }))).toBe(true)
    expect(isTypingTarget(el('BUTTON', { role: 'menuitem' }))).toBe(true)
  })

  it('never fires inside a dialog, a help popover or a menu', () => {
    expect(isTypingTarget(el('BUTTON', { inside: {} }))).toBe(true)
  })

  it('fires on the page, on buttons, links and checkboxes', () => {
    expect(isTypingTarget(null)).toBe(false)
    expect(isTypingTarget(el('BODY'))).toBe(false)
    expect(isTypingTarget(el('BUTTON'))).toBe(false)
    expect(isTypingTarget(el('A'))).toBe(false)
    expect(isTypingTarget(el('INPUT', { type: 'checkbox' }))).toBe(false)
  })

  it('leaves Enter to the focused control', () => {
    expect(ownsEnter(el('BUTTON'))).toBe(true)
    expect(ownsEnter(el('A'))).toBe(true)
    expect(ownsEnter(el('INPUT', { type: 'checkbox' }))).toBe(true)
    expect(ownsEnter(el('TR'))).toBe(false)
    expect(ownsEnter(null)).toBe(false)
  })
})

describe('moving between rows', () => {
  it('starts at the first row with J and the last with K, and stops at the ends', () => {
    expect(moveIndex(-1, 5, 1)).toBe(0)
    expect(moveIndex(-1, 5, -1)).toBe(4)
    expect(moveIndex(0, 5, 1)).toBe(1)
    expect(moveIndex(4, 5, 1)).toBe(4)
    expect(moveIndex(0, 5, -1)).toBe(0)
    expect(moveIndex(2, 0, 1)).toBe(-1)
    expect(moveIndex(9, 5, 1)).toBe(0) // the focused row left the list
  })

  it('keeps the place after a row is confirmed away', () => {
    expect(indexAfterRemoval(2, 4)).toBe(2)
    expect(indexAfterRemoval(4, 4)).toBe(3)
    expect(indexAfterRemoval(0, 0)).toBe(-1)
    expect(indexAfterRemoval(-1, 3)).toBe(0)
  })
})

describe('the shortcuts sheet', () => {
  it('has a label in both languages for every shortcut it lists', () => {
    for (const locale of [ar, en] as Record<string, unknown>[]) {
      const s = locale.shortcuts as Record<string, Record<string, string>>
      for (const g of SHORTCUT_GROUPS) {
        expect(s[g.id]?.title, g.id).toBeTruthy()
        for (const item of g.items) expect(s[g.id]?.[item.id], `${g.id}.${item.id}`).toBeTruthy()
      }
    }
  })

  it('lists the board and inbox keys once each', () => {
    for (const g of SHORTCUT_GROUPS) {
      const keys = g.items.flatMap((i) => i.keys)
      expect(new Set(keys).size, g.id).toBe(keys.length)
    }
    expect(SHORTCUT_GROUPS.find((g) => g.id === 'board')?.items.map((i) => i.id)).toEqual(['move', 'open', 'confirm', 'select', 'filters'])
  })
})
