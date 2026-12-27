<script setup lang="ts">
import type { components } from '~/types/api'

/** Staff-only notes on a workspace or a user (#429): who called, what was promised. Never shown to sellers. */
type Note = components['schemas']['AdminNote']
const props = defineProps<{ subjectType: 'workspace' | 'user'; subjectId: string }>()

const { t } = useI18n()
const { when } = useWhen()
const session = useAdminSession()
const api = useAdminApi()
const notes = ref<Note[]>([])
const body = ref('')
const busy = ref(false)
const error = ref<string | null>(null)
const query = computed(() => ({ subject_type: props.subjectType, subject_id: props.subjectId }))

onMounted(async () => {
  if (!session.can('platform.notes.write')) return
  try {
    notes.value = (await adminCall(() => api.GET('/admin/notes', { params: { query: query.value } }))).data
  } catch {
    error.value = t('errors.generic')
  }
})

useLive('notes', async () => { notes.value = (await adminCall(() => api.GET('/admin/notes', { params: { query: query.value } }), false, true)).data }, { when: () => session.can('platform.notes.write') && !busy.value })

async function add() {
  if (body.value.trim().length < 2 || busy.value) return
  busy.value = true
  error.value = null
  const typed = body.value
  try {
    const note = (await adminCall(() => api.POST('/admin/notes', { params: { query: { subject_type: props.subjectType, subject_id: props.subjectId } }, body: { body: typed.trim() } }))).data
    notes.value = [note, ...notes.value]
    if (body.value === typed) body.value = ''
  } catch {
    error.value = t('errors.generic')
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <HqCard v-if="session.can('platform.notes.write')" :title="t('notes.title')">
    <p class="text-caption text-muted">{{ t('notes.hint') }}</p>
    <form class="mt-2.5 flex flex-col gap-2" @submit.prevent="add">
      <UiTextarea v-model="body" :label="t('notes.new')" :rows="2" :maxlength="4000" dir="auto" :placeholder="t('notes.placeholder')" />
      <div><UiButton type="submit" size="sm" variant="secondary" :loading="busy" :disabled="body.trim().length < 2">{{ t('notes.add') }}</UiButton></div>
    </form>
    <UiAlert v-if="error" class="mt-2" tone="danger" live="assertive">{{ error }}</UiAlert>
    <ul class="mt-3 divide-y divide-line-soft border-t border-line-soft">
      <li v-for="n in notes" :key="n.id" class="py-2.5 last:pb-0">
        <p class="flex flex-wrap items-center gap-x-2 text-caption text-muted"><HqPerson :name="n.author" /> {{ when(n.created_at) }}</p>
        <p class="mt-1 rounded-control bg-warning-bg px-3 py-2 break-words whitespace-pre-line text-warning" dir="auto">{{ n.body }}</p>
      </li>
      <li v-if="!notes.length" class="pt-2.5 text-caption text-muted">{{ t('notes.none') }}</li>
    </ul>
  </HqCard>
</template>
