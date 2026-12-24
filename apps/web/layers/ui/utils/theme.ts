/**
 * The theme's pure logic (useTheme and /theme.js share the storage key and the rule). A person picks light, dark
 * or "same as my device"; what is painted is light or dark.
 */
export type ThemeChoice = 'light' | 'dark' | 'device'
export type Theme = 'light' | 'dark'

export const THEME_KEY = 'trik.theme'
export const THEME_CHOICES: readonly ThemeChoice[] = ['light', 'dark', 'device']

/** What was stored, or `device` for anything else (nothing stored, an old value, blocked storage). */
export function parseThemeChoice(raw: string | null | undefined): ThemeChoice {
  return raw === 'light' || raw === 'dark' ? raw : 'device'
}

/** The theme to paint for a choice, given whether the device prefers dark. */
export function resolveTheme(choice: ThemeChoice, deviceDark: boolean): Theme {
  return choice === 'device' ? (deviceDark ? 'dark' : 'light') : choice
}
