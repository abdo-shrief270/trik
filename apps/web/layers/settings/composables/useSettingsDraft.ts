import type { Ref } from 'vue'

/**
 * A settings form's draft: a copy of what the API answered, to edit; how many fields differ; and the two ways out.
 *
 *   const form = useSettingsDraft(() => data.value)           // the saved answer (null while loading)
 *   <UiInput v-model="form.draft.value.name" … />
 *   <SettingsFrame :dirty="form.changes.value" :saving="saving" @save="save" @discard="form.reset()">
 *   async function save() { data.value = await put(form.draft.value) }   // the draft follows the new answer
 *
 * The draft follows the saved answer whenever that changes and nothing was edited; an edited draft is never
 * overwritten by a refresh (unsaved changes are not lost silently). Another workspace drops the edits: they must never
 * be saved into it (the switcher asks first).
 */
export function useSettingsDraft<T extends Record<string, unknown>>(saved: () => T | null | undefined) {
  const draft = ref(null) as Ref<T | null>
  const base = ref(null) as Ref<T | null>
  const changed = computed(() => changedFields(base.value, draft.value))
  const reset = () => { draft.value = base.value ? cloneDraft(base.value) : null }
  const session = useSessionStore()
  watch(() => session.workspaceId, reset) // before the watch below: the new workspace's answer finds a clean draft
  watch(saved, (value) => {
    const dirty = changed.value.length > 0
    base.value = value ? cloneDraft(value) : null
    if (!dirty || !draft.value) reset()
  }, { immediate: true, deep: true })
  return {
    draft,
    /** What the API last answered (a copy). */
    base: readonly(base) as Readonly<Ref<T | null>>,
    changed,
    changes: computed(() => changed.value.length),
    dirty: computed(() => changed.value.length > 0),
    reset,
    /** After a save whose answer is not the watched source: take this as the saved state. */
    commit(value: T) { base.value = cloneDraft(value); draft.value = cloneDraft(value) },
    /** The changed fields only, for a PATCH. */
    patch: (): Partial<T> => (base.value && draft.value ? onlyChanges(base.value, draft.value) : {}),
  }
}
