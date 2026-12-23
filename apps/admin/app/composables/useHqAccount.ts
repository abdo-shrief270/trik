/** What the account menu, the phone menu and the command bar share: signing out, the other language, "your access". */
export function useHqAccount() {
  const { locale, setLocale } = useI18n()
  const session = useAdminSession()
  const access = useState('hq-access', () => false)
  const signingOut = useState('hq-signing-out', () => false)
  const other = computed(() => (locale.value === 'ar' ? { code: 'en' as const, name: 'English' } : { code: 'ar' as const, name: 'العربية' }))

  async function signOut() {
    signingOut.value = true
    try {
      await adminCall(() => useAdminApi().DELETE('/admin/session'))
    } catch {
      // signed out either way
    } finally {
      session.clear()
      useHqCounts().clear()
      useHqCommand().forget()
      signingOut.value = false
      await navigateTo('/sign-in')
    }
  }
  return { access, signingOut, signOut, other, switchLanguage: () => setLocale(other.value.code) }
}
