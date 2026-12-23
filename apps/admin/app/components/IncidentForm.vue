<script setup lang="ts">
import type { components as Api } from '~/types/api'

/** Publish an incident or planned maintenance on the public status page (#440; H13), in both languages. */
type Incident = Api['schemas']['AdminStatusIncident']
type Component = Incident['components'][number]
defineProps<{ components: readonly Component[] }>()
const emit = defineEmits<{ published: [incident: Incident] }>()
const { t } = useI18n()
const api = useAdminApi()
const form = reactive({
  kind: 'incident' as 'incident' | 'maintenance', impact: 'minor' as Incident['impact'], components: [] as Component[],
  title_ar: '', title_en: '', body_ar: '', body_en: '', scheduled_start: '', scheduled_end: '',
})
const busy = ref(false)
const error = ref<string | null>(null)
const canPublish = computed(() => form.components.length > 0 && [form.title_ar, form.title_en, form.body_ar, form.body_en].every((x) => x.trim().length >= 3)
  && (form.kind === 'incident' || (form.scheduled_start && form.scheduled_end)))
const problem = (e: unknown) => (e instanceof ApiError ? (Object.values(e.problem.errors ?? {})[0]?.[0] ?? e.problem.detail ?? t('errors.generic')) : t('errors.generic'))
async function publish() {
  if (!canPublish.value || busy.value) return
  busy.value = true
  error.value = null
  const maintenance = form.kind === 'maintenance'
  // public at once: what is published is what was on screen when the button was pressed
  const body = {
    kind: form.kind, status: maintenance ? 'scheduled' as const : 'investigating' as const, impact: form.impact, components: [...form.components],
    title_ar: form.title_ar.trim(), title_en: form.title_en.trim(), body_ar: form.body_ar.trim(), body_en: form.body_en.trim(),
    scheduled_start: maintenance ? fromCairoInput(form.scheduled_start) : null,
    scheduled_end: maintenance ? fromCairoInput(form.scheduled_end) : null,
  }
  try {
    const created = (await adminCall(() => api.POST('/admin/status/incidents', { body }))).data
    useToast().success(t('states.done.statusPublished'))
    Object.assign(form, { components: [], title_ar: '', title_en: '', body_ar: '', body_en: '', scheduled_start: '', scheduled_end: '' })
    emit('published', created)
  } catch (e) {
    error.value = problem(e)
  } finally {
    busy.value = false
  }
}

const kindOptions = computed(() => (['incident', 'maintenance'] as const).map((k) => ({ value: k, label: t(`st.short.${k}`) })))
const impactOptions = computed(() => (['none', 'minor', 'major', 'critical'] as const).map((o) => ({ value: o, label: t(`st.i.${o}`) })))
function toggleComponent(c: Component, on: boolean) {
  form.components = on ? [...form.components.filter((x) => x !== c), c] : form.components.filter((x) => x !== c)
}
</script>

<template>
  <form class="flex flex-col gap-3" @submit.prevent="publish">
    <UiSegmented v-model="form.kind" :label="t('st.kind')" :options="kindOptions" size="sm" block />
    <UiSelect v-model="form.impact" :label="t('st.impact')" :options="impactOptions" />
    <fieldset>
      <legend class="mb-1.5 font-medium">{{ t('st.components') }}</legend>
      <div class="grid grid-cols-2 gap-x-3 gap-y-2.5"><UiCheckbox v-for="c in components" :key="c" :model-value="form.components.includes(c)" :label="t(`st.c.${c}`)" @update:model-value="(on: boolean) => toggleComponent(c, on)" /></div>
    </fieldset>
    <UiInput v-model="form.title_en" :label="t('st.titleEn')" dir="ltr" />
    <UiInput v-model="form.title_ar" :label="t('st.titleAr')" dir="rtl" />
    <UiTextarea v-model="form.body_en" :label="t('st.bodyEn')" :rows="2" dir="ltr" />
    <UiTextarea v-model="form.body_ar" :label="t('st.bodyAr')" :rows="2" dir="rtl" />
    <template v-if="form.kind === 'maintenance'">
      <HqDateTimeField v-model="form.scheduled_start" :label="t('st.from')" :hint="t('when.cairo')" />
      <HqDateTimeField v-model="form.scheduled_end" :label="t('st.to')" :hint="t('when.cairo')" />
    </template>
    <UiAlert v-if="error" tone="danger" live="assertive">{{ error }}</UiAlert>
    <p class="text-caption text-muted">{{ t('states.status.publishHint') }}</p>
    <UiButton type="submit" block :loading="busy" :disabled="!canPublish">{{ t('st.publishBtn') }}</UiButton>
  </form>
</template>
