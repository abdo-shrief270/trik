<script setup lang="ts">
import type { components } from '~/types/api'

/** A new announcement (H17): the kind, both languages, when, for whom, and how sellers will see it. */
type Announcement = components['schemas']['AdminAnnouncement']
const emit = defineEmits<{ created: [announcement: Announcement] }>()
const { t, locale } = useI18n()
const api = useAdminApi()
const empty = () => ({ tone: 'info' as Announcement['tone'], body_ar: '', body_en: '', starts_at: '', ends_at: '', reason: '' })
const form = reactive(empty())
const workspaces = ref<{ id: string; name: string }[]>([])
const busy = ref(false)
const error = ref<string | null>(null)
const starts = computed(() => (form.starts_at ? fromCairoInput(form.starts_at) : null))
const ends = computed(() => (form.ends_at ? fromCairoInput(form.ends_at) : null))
const endsError = computed(() => (ends.value && Date.parse(ends.value) <= (starts.value ? Date.parse(starts.value) : Date.now()) ? t('ann.endsBefore') : undefined))
const ready = computed(() => form.body_ar.trim().length >= 3 && form.body_en.trim().length >= 3 && form.reason.trim().length >= 3 && !endsError.value)
async function create() {
  if (!ready.value || busy.value) return
  busy.value = true
  error.value = null
  // no workspace named means every seller: what is sent is what was on screen when the button was pressed
  const body = {
    tone: form.tone, body_ar: form.body_ar.trim(), body_en: form.body_en.trim(), reason: form.reason.trim(), starts_at: starts.value, ends_at: ends.value,
    ...(workspaces.value.length ? { workspace_ids: workspaces.value.map((w) => w.id) } : {}),
  }
  try {
    const created = (await adminCall(() => api.POST('/admin/announcements', { body }))).data
    useToast().success(t('states.done.announcementPublished'))
    Object.assign(form, empty())
    workspaces.value = []
    emit('created', created)
  } catch (e) {
    error.value = e instanceof ApiError ? (Object.values(e.problem.errors ?? {})[0]?.[0] ?? e.problem.detail ?? t('errors.generic')) : t('errors.generic')
  } finally {
    busy.value = false
  }
}
const tones = computed(() => (['info', 'warning', 'incident'] as const).map((o) => ({ value: o, label: t(`ann.tones.${o}`) })))
const preview = computed(() => (locale.value === 'ar' ? form.body_ar : form.body_en).trim())
</script>

<template>
  <HqCard :title="t('ann.new')">
    <form class="flex flex-col gap-3" @submit.prevent="create">
      <UiSelect v-model="form.tone" :label="t('ann.tone')" :options="tones" />
      <UiTextarea v-model="form.body_en" :label="t('ann.bodyEn')" :rows="3" :maxlength="500" dir="ltr" />
      <UiTextarea v-model="form.body_ar" :label="t('ann.bodyAr')" :rows="3" :maxlength="500" dir="rtl" />
      <HqDateTimeField v-model="form.starts_at" :label="t('ann.starts')" :hint="t('ann.startsHint')" />
      <HqDateTimeField v-model="form.ends_at" :label="t('ann.ends')" :hint="t('ann.endsHint')" :error="endsError" />
      <div>
        <HqWorkspaceFind :label="t('ann.workspaces')" :hint="t('ann.workspacesFind')" :taken="workspaces.map((w) => w.id)" @pick="(w) => (workspaces = [...workspaces, w])" />
        <ul v-if="workspaces.length" class="mt-2 flex flex-wrap gap-1.5"><li v-for="w in workspaces" :key="w.id" class="inline-flex items-center gap-1 rounded-control bg-indigo-soft py-0.5 ps-2 pe-1 text-caption text-indigo-strong"><bdi>{{ w.name }}</bdi><button type="button" class="relative grid size-6 place-items-center rounded-chip hit-44 hover:bg-indigo/10" :aria-label="t('ui.filters.remove', { label: w.name })" @click="workspaces = workspaces.filter((x) => x.id !== w.id)"><UiIcon name="x" :size="12" /></button></li></ul>
      </div>
      <UiInput v-model="form.reason" :label="t('actions.reason')" :hint="t('actions.reasonHint')" maxlength="500" dir="auto" />
      <UiAlert v-if="error" tone="danger" live="assertive">{{ error }}</UiAlert>
      <UiButton type="submit" block :loading="busy" :disabled="!ready">{{ t('ann.publish') }}</UiButton>
    </form>
  </HqCard>
  <HqCard :title="t('ann.preview')">
    <UiAlert :tone="form.tone === 'incident' ? 'danger' : form.tone" :dismissible="false"><span dir="auto">{{ preview || t('ann.previewEmpty') }}</span></UiAlert>
    <p class="mt-2 text-caption text-muted">{{ t('ann.previewHint') }}</p>
  </HqCard>
</template>
