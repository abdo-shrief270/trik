import { computed, readonly, ref } from 'vue'
import { parseThemeChoice, resolveTheme, THEME_KEY, type Theme, type ThemeChoice } from '../utils/theme'

/**
 * The theme: light, dark or "same as my device", kept per person on this device (localStorage `trik.theme`).
 * `/theme.js` (loaded from <head>, before the first paint) has already set `<html data-theme>`; this takes over:
 * it applies a new choice at once, follows the device while the choice is `device`, and keeps other tabs in step.
 *
 *   const { choice, theme, set } = useTheme()
 *   set('dark')
 *
 * One state for the whole app (module scope), so every UiThemePicker shows the same value.
 */
const choice = ref<ThemeChoice>('device')
const deviceDark = ref(false)
let started = false

function read(): ThemeChoice {
  try { return parseThemeChoice(localStorage.getItem(THEME_KEY)) } catch { return 'device' }
}
function apply() {
  if (typeof document === 'undefined') return
  const theme = resolveTheme(choice.value, deviceDark.value)
  document.documentElement.setAttribute('data-theme', theme)
  // the browser bar follows the page (the value is read from the tokens, so no colour is written here)
  const meta = document.querySelector('meta[name="theme-color"]')
  const surface = getComputedStyle(document.documentElement).getPropertyValue('--trik-surface-page').trim()
  if (meta && surface) meta.setAttribute('content', surface)
}
function start() {
  if (started || typeof window === 'undefined') return
  started = true
  choice.value = read()
  const device = typeof window.matchMedia === 'function' ? window.matchMedia('(prefers-color-scheme: dark)') : null
  deviceDark.value = device?.matches ?? false
  device?.addEventListener('change', (e) => { deviceDark.value = e.matches; apply() })
  // another tab changed it
  window.addEventListener('storage', (e) => { if (e.key === THEME_KEY) { choice.value = parseThemeChoice(e.newValue); apply() } })
  apply()
}

export function useTheme() {
  start()
  function set(next: ThemeChoice) {
    choice.value = next
    try {
      if (next === 'device') localStorage.removeItem(THEME_KEY)
      else localStorage.setItem(THEME_KEY, next)
    } catch { /* blocked storage: the choice lasts until the page is closed */ }
    apply()
  }
  return { choice: readonly(choice), theme: computed<Theme>(() => resolveTheme(choice.value, deviceDark.value)), set }
}
