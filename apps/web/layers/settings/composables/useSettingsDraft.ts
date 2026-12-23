import type { Ref } from 'vue'

/**
 * A settings form's draft: a copy of what the API answered, to edit; how many fields differ; and the two ways out.
 *
 *   const form = useSettingsDraft(() => data.value)           // the saved answer (null while loading)
 *   <UiInput v-model="form.draft.value.name" … />
 *   <SettingsFrame :dirty="form.changes.value" :saving="saving" @save="save" @discard="form.reset()">
 *   async function save() { data.value = await put(form.patch()); form.commit(data.value) }
 *
 * The draft follows the saved answer; when that changes under an edit, the fields edited here keep what was typed and the
 * others take the new value (mergeDraft), so nothing typed is lost and nothing untouched is written back. After a save
 * call `commit()`: the API may answer "1000" for a typed "1,000", which would still count as a change. Another workspace
 * drops the edits: they must never be saved into it (the switcher asks first).
 */
export function useSettingsDraft<T extends Record<string, unknown>>(saved: () => T | null | undefined) {
  const draft = ref(null) as Ref<T | null>
  const base = ref(null) as Ref<T | null>
  const changed = computed(() => changedFields(base.value, draft.value))
  const reset = () => { draft.value = base.value ? cloneDraft(base.value) : null }
  const session = useSessionStore()
  watch(() => session.workspaceId, reset) // before the watch below: the new workspace's answer finds a clean draft
  watch(saved, (value) => {
    const [before, mine, edited] = [base.value, draft.value, changed.value.length > 0]
    if (!value && edited) return // a refresh that failed: keep what was typed, and what it is compared with
    base.value = value ? cloneDraft(value) : null
    if (!edited || !before || !mine || !base.value) return reset()
    draft.value = mergeDraft(before, mine, base.value)
  }, { immediate: true, deep: true })
  return {
    draft,
    /** What the API last answered (a copy). */
    base: readonly(base) as Readonly<Ref<T | null>>,
    changed,
    changes: computed(() => changed.value.length),
    dirty: computed(() => changed.value.length > 0),
    reset,
    /** After a save: what the API answered is the saved state, and the draft starts again from it. */
    commit(value: T) { base.value = cloneDraft(value); draft.value = cloneDraft(value) },
    /** The changed fields only, for a PATCH. */
    patch: (): Partial<T> => (base.value && draft.value ? onlyChanges(base.value, draft.value) : {}),
  }
}
