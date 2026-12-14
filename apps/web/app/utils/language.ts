/**
 * Which language the app shows once someone is signed in (#89). The account's language (`user.locale`) is the one
 * source of truth: every device follows it. The one exception is a language the person picked on a signed-out page
 * (sign-in, sign-up) just before signing in: that choice is kept and saved to the account, so the page they chose
 * to read in English does not flip back to Arabic. Tested in tests/unit/language.spec.ts.
 */
export type AppLocale = 'ar' | 'en'

export const isAppLocale = (v: unknown): v is AppLocale => v === 'ar' || v === 'en'

/**
 * `account`: `user.locale` from /auth/me; `ui`: what the page shows now; `picked`: what they chose while signed out
 * (this tab), if anything. Returns the language to show and, when the account must change, the one to save.
 */
export function resolveLocale(input: { account: unknown; ui: string; picked?: unknown }): { show: AppLocale; save: AppLocale | null } {
  const ui: AppLocale = isAppLocale(input.ui) ? input.ui : 'ar'
  if (isAppLocale(input.picked)) return { show: input.picked, save: input.picked !== input.account ? input.picked : null }
  // An older API without the field: keep what the device shows.
  if (!isAppLocale(input.account)) return { show: ui, save: null }
  return { show: input.account, save: null }
}

/**
 * Whether a session poll may put the account's language on the page: not while a language change is being saved, and
 * not right after one failed (the page shows what the person picked; the old account value would flip it back).
 */
export const shouldFollowAccountLocale = (state: { saving: boolean; unsaved: boolean }): boolean => !state.saving && !state.unsaved
