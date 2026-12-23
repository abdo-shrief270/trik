/**
 * Unsaved changes are never lost silently: leaving the page (a link, the back button, another workspace) asks first,
 * and closing or reloading the tab gets the browser's own question. SettingsFrame calls it for every page that
 * passes `dirty`; a page with a form inside a dialog can call it too.
 */
export function useUnsavedGuard(dirty: () => boolean) {
  const { t } = useI18n()
  const confirm = useConfirm()
  let asking = false
  onBeforeRouteLeave(async () => {
    if (!dirty() || asking) return true
    asking = true
    try {
      return await confirm({ title: t('settingsUi.leave.title'), body: t('settingsUi.leave.body'), confirmLabel: t('settingsUi.leave.confirm'), cancelLabel: t('settingsUi.leave.stay'), tone: 'danger' })
    } finally {
      asking = false
    }
  })
  const onUnload = (e: BeforeUnloadEvent) => { if (dirty()) e.preventDefault() }
  onMounted(() => window.addEventListener('beforeunload', onUnload))
  onBeforeUnmount(() => window.removeEventListener('beforeunload', onUnload))
}
