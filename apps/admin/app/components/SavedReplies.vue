<script setup lang="ts">
import type { components } from '~/types/api'

/** The desk's saved replies: add, change and (for leads) remove. They are texts for sellers, shared by all staff. */
type Reply = components['schemas']['DeskSavedReply']
const replies = defineModel<Reply[]>('replies', { required: true })
const emit = defineEmits<{ close: [] }>()
const { t } = useI18n()
const session = useAdminSession()
const api = useAdminApi()
const confirm = useConfirm()
const open = ref(true)
watch(open, (v) => { if (!v) emit('close') })
const editing = ref<string | null>(null) // an id, or 'new'
const form = reactive({ title: '', body: '', language: '' })
const busy = ref(false)
const error = ref<string | null>(null)
const languages = computed(() => [{ value: '', label: t('desk.anyLanguage') }, { value: 'ar', label: 'العربية' }, { value: 'en', label: 'English' }])
function edit(r?: Reply) {
  editing.value = r?.id ?? 'new'
  Object.assign(form, { title: r?.title ?? '', body: r?.body ?? '', language: r?.language ?? '' })
  error.value = null
}
const ready = computed(() => form.title.trim().length >= 2 && form.body.trim().length >= 2)
const words = (e: unknown) => (e instanceof ApiError ? (Object.values(e.problem.errors ?? {})[0]?.[0] ?? e.problem.detail ?? t('errors.generic')) : t('errors.generic'))
async function save() {
  if (!ready.value || busy.value) return
  busy.value = true
  error.value = null
  const body = { title: form.title.trim(), body: form.body.trim(), language: (form.language || null) as Reply['language'] }
  const id = editing.value!
  try {
    if (id === 'new') replies.value = [...replies.value, (await adminCall(() => api.POST('/admin/desk/saved-replies', { body }))).data]
    else {
      const next = (await adminCall(() => api.PATCH('/admin/desk/saved-replies/{reply}', { params: { path: { reply: id } }, body }))).data
      replies.value = replies.value.map((r) => (r.id === next.id ? next : r))
    }
    editing.value = null
    useToast().success(t('desk.savedDone'))
  } catch (e) {
    error.value = words(e)
  } finally {
    busy.value = false
  }
}
async function remove(r: Reply) {
  if (!(await confirm({ title: t('desk.removeSaved'), body: t('desk.removeSavedBody', { title: r.title }), confirmLabel: t('desk.removeSaved'), tone: 'danger' }))) return
  try {
    await adminCall(() => api.DELETE('/admin/desk/saved-replies/{reply}', { params: { path: { reply: r.id } } }))
    replies.value = replies.value.filter((x) => x.id !== r.id)
  } catch (e) {
    useToast().error(words(e))
  }
}
</script>

<template>
  <UiSheet v-model="open" :title="t('desk.saved')">
    <form v-if="editing" id="saved-reply" class="flex flex-col gap-3" @submit.prevent="save">
      <UiInput v-model="form.title" :label="t('desk.savedTitle')" maxlength="120" dir="auto" />
      <UiSelect v-model="form.language" :label="t('desk.savedLanguage')" :options="languages" />
      <UiTextarea v-model="form.body" :label="t('desk.savedBody')" :rows="7" :maxlength="5000" dir="auto" />
      <UiAlert v-if="error" tone="danger" live="assertive">{{ error }}</UiAlert>
    </form>
    <template v-else>
      <UiEmptyState v-if="!replies.length" compact icon="book" :title="t('desk.noSaved')" />
      <ul v-else class="divide-y divide-line-soft">
        <li v-for="r in replies" :key="r.id" class="flex items-start gap-2 py-3"><div class="min-w-0 flex-1"><p class="font-semibold"><bdi>{{ r.title }}</bdi></p><p class="line-clamp-2 text-caption text-muted"><bdi>{{ r.body }}</bdi></p></div>
          <UiButton icon="edit" size="sm" variant="ghost" :label="t('desk.editSaved', { title: r.title })" @click="edit(r)" /><UiButton v-if="session.can('platform.desk.assign')" icon="trash" size="sm" variant="ghost" :label="t('desk.removeOne', { title: r.title })" @click="remove(r)" /></li>
      </ul>
    </template>
    <template #footer>
      <template v-if="editing"><UiButton variant="secondary" :disabled="busy" @click="editing = null">{{ t('ui.back') }}</UiButton><UiButton type="submit" form="saved-reply" :loading="busy" :disabled="!ready">{{ t('ui.save') }}</UiButton></template>
      <UiButton v-else @click="edit()"><UiIcon name="plus" :size="16" />{{ t('desk.newSaved') }}</UiButton>
    </template>
  </UiSheet>
</template>
