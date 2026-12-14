<script setup lang="ts">
import type { components } from '~/types/api'

/** Staff-only notes on a workspace or a user (#429): who called, what was promised. Never shown to sellers. */
type Note = components['schemas']['AdminNote']
const props = defineProps<{ subjectType: 'workspace' | 'user'; subjectId: string }>()

const { t, locale } = useI18n()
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

async function add() {
  if (body.value.trim().length < 2) return
  busy.value = true
  error.value = null
  try {
    const note = (await adminCall(() => api.POST('/admin/notes', { params: { query: query.value }, body: { body: body.value.trim() } }))).data
    notes.value = [note, ...notes.value]
    body.value = ''
  } catch {
    error.value = t('errors.generic')
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <UiCard v-if="session.can('platform.notes.write')" :title="t('notes.title')" :description="t('notes.hint')" class="border-warning/30 bg-warning-bg/40">
    <form class="flex flex-col gap-2" @submit.prevent="add">
      <UiTextarea v-model="body" :label="t('notes.new')" hide-label :rows="2" :maxlength="4000" dir="auto" :placeholder="t('notes.placeholder')" />
      <div class="flex justify-end"><UiButton type="submit" size="sm" :loading="busy" :disabled="body.trim().length < 2">{{ t('notes.add') }}</UiButton></div>
    </form>
    <UiAlert v-if="error" class="mt-2" tone="danger" live="assertive">{{ error }}</UiAlert>
    <ul class="mt-3 flex flex-col gap-2 text-sm">
      <li v-for="n in notes" :key="n.id" class="rounded-control bg-surface p-3">
        <p class="break-words whitespace-pre-line" dir="auto">{{ n.body }}</p>
        <p class="mt-1 text-caption text-muted"><span dir="auto">{{ n.author }}</span> · {{ relativeTime(n.created_at, locale) }}</p>
      </li>
      <li v-if="!notes.length" class="text-muted">{{ t('notes.none') }}</li>
    </ul>
  </UiCard>
</template>
