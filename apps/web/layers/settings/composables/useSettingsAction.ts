/**
 * One write of a settings page: busy while it runs, a toast when it worked, and our own words when it did not.
 *
 *   const { busy, run } = useSettingsAction()
 *   const ok = await run('save', () => call(useApi().PATCH(…)), t('settingsUi.saved'))
 *
 * `busy` is the key of what is running (a row's id, a button's name), so only that control shows its spinner.
 * A second call while one runs is ignored. `onError(e)` returning a text (or true) replaces the usual message.
 */
export function useSettingsAction() {
  const { t } = useI18n()
  const toast = useToast()
  const busy = ref<string | null>(null)
  const message = (e: unknown) => t(e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic')

  async function run(key: string, action: () => Promise<unknown>, done?: string, onError?: (e: unknown) => string | true | undefined): Promise<boolean> {
    if (busy.value) return false
    busy.value = key
    try {
      await action()
      if (done) toast.success(done)
      return true
    } catch (e) {
      const own = onError?.(e)
      if (own !== true) toast.error(own ?? message(e))
      return false
    } finally {
      busy.value = null
    }
  }
  return { busy: readonly(busy), run, message }
}
