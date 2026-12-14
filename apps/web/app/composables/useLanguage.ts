import type { AppLocale } from '~/utils/language'

/** What someone picked on a signed-out page, kept for this tab until they sign in (see resolveLocale). */
const PICKED_KEY = 'trik.locale.picked'

function storage(): Storage | null {
  try { return import.meta.client ? sessionStorage : null } catch { return null }
}

/** Read once at sign-in, then forgotten. */
export function takePickedLocale(): string | null {
  const s = storage()
  const v = s?.getItem(PICKED_KEY) ?? null
  s?.removeItem(PICKED_KEY)
  return v
}

/**
 * The interface language, in one place (#89): the account menu, the "More" sheet, the account page and the
 * signed-out pages all switch through `set()`. Signed in, the choice is saved to the account (PATCH /auth/me), so
 * the other devices and Trik's emails follow; the page switches at once, without waiting for the answer.
 *
 *   const { current, other, languages, set } = useLanguage()
 */
export function useLanguage() {
  const { t, locale, locales, setLocale } = useI18n()
  const session = useSessionStore()
  const toast = useToast()

  const languages = computed(() => locales.value.map((l) => ({ value: l.code as AppLocale, label: l.name ?? l.code })))
  const other = computed(() => locales.value.find((l) => l.code !== locale.value))

  async function set(code: string) {
    if (!isAppLocale(code) || code === locale.value) return
    await setLocale(code)
    if (!session.user) {
      storage()?.setItem(PICKED_KEY, code)
      return
    }
    try {
      await session.saveLocale(code)
    } catch (e) {
      // The page already changed (and this device remembers it); say that the account did not.
      toast.error(t(e instanceof ApiError && e.status !== 0 ? 'language.notSaved' : 'errors.network'))
    }
  }

  return { current: computed(() => locale.value as AppLocale), other, languages, set }
}
