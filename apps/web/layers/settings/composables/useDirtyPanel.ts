/**
 * The end panel of a settings list whose panel is a form: which row is open, whether it folds, and asking before an
 * edited form is replaced or closed.
 *
 *   const { item, panel, dirty, open } = useDirtyPanel<Rule>()   // item: undefined (closed), null (a new one) or a row
 */
export function useDirtyPanel<T>() {
  const { t } = useI18n()
  const confirm = useConfirm()
  const item = shallowRef<T | null | undefined>(undefined)
  const panel = ref(false)
  const dirty = ref(false)
  useUnsavedGuard(() => dirty.value)
  // The open row belongs to the workspace it was opened in.
  const session = useSessionStore()
  watch(() => session.workspaceId, () => void open(undefined, true))
  async function open(next: T | null | undefined, force = false) {
    if (dirty.value && !force && !(await confirm({ title: t('settingsUi.leave.title'), body: t('settingsUi.leave.body'), confirmLabel: t('settingsUi.leave.confirm'), cancelLabel: t('settingsUi.leave.stay'), tone: 'danger' }))) {
      panel.value = true // the folded panel may have closed itself: what was typed is still there
      return
    }
    dirty.value = false
    item.value = next
    panel.value = next !== undefined
  }
  return { item, panel, dirty, open }
}
