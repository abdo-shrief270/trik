// The forms on screen that can hold unsaved changes: what switching workspace asks about.
const guards = new Set<() => boolean>()
// One question per navigation, however many forms of the page hold changes; a second navigation (Back pressed again)
// while the question is open goes nowhere.
let asking = false
let agreed: object | null = null

/**
 * Before switching workspace: true when nothing is unsaved, or the member chose to leave it. The page stays open on a
 * switch, so the router's guard never runs; the drafts drop themselves once the workspace changes.
 */
export function useWorkspaceLeave() {
  const { t } = useI18n()
  const confirm = useConfirm()
  return async (): Promise<boolean> => {
    if (![...guards].some((dirty) => dirty())) return true
    return confirm({ title: t('settingsUi.leave.title'), body: t('settingsUi.leave.body'), confirmLabel: t('settingsUi.leave.confirm'), cancelLabel: t('settingsUi.leave.stay'), tone: 'danger' })
  }
}

/**
 * Unsaved changes are never lost silently: leaving the page (a link, the back button, another workspace) asks first,
 * and closing or reloading the tab gets the browser's own question. SettingsFrame calls it for every page that
 * passes `dirty`; a page with a form inside a dialog can call it too.
 */
export function useUnsavedGuard(dirty: () => boolean) {
  const { t } = useI18n()
  const confirm = useConfirm()
  onBeforeRouteLeave(async (to) => {
    if (!dirty() || agreed === to) return true
    if (asking) return false
    asking = true
    try {
      const leave = await confirm({ title: t('settingsUi.leave.title'), body: t('settingsUi.leave.body'), confirmLabel: t('settingsUi.leave.confirm'), cancelLabel: t('settingsUi.leave.stay'), tone: 'danger' })
      if (leave) agreed = to
      return leave
    } finally {
      asking = false
    }
  })
  const onUnload = (e: BeforeUnloadEvent) => { if (dirty()) e.preventDefault() }
  onMounted(() => { guards.add(dirty); window.addEventListener('beforeunload', onUnload) })
  onBeforeUnmount(() => { guards.delete(dirty); window.removeEventListener('beforeunload', onUnload) })
}
