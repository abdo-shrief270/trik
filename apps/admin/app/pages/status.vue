<script setup lang="ts">
import type { components } from '~/types/api'

/** The public status page (#440): what the signals say now, and the incidents and maintenance staff publish. */
type Incident = components['schemas']['AdminStatusIncident']
type Computed = Record<string, string>

const COMPONENTS = ['website', 'web_app', 'api', 'whatsapp_receiving', 'whatsapp_sending', 'store_sync', 'realtime', 'email'] as const
type Component = typeof COMPONENTS[number]
const { t, locale } = useI18n()
const api = useAdminApi()
useHead({ title: () => `${t('nav.status')} · Trik admin` })

const items = ref<Incident[]>([])
const computedStates = ref<Computed>({})
const failed = ref(false)
const loading = ref(true)
const ready = ref(false) // the first answer arrived (or failed): the skeleton is over, and a retry never hides a form being typed in
const ago = (iso?: string | null) => (iso ? relativeTime(iso, locale.value) : '–')
async function load() {
  loading.value = true
  try {
    const res = await adminCall(() => api.GET('/admin/status/incidents'))
    items.value = res.data
    computedStates.value = res.computed as Computed
    failed.value = false
  } catch {
    failed.value = true
  } finally {
    loading.value = false
    ready.value = true
  }
}
onMounted(load)
const stateTone = (s?: string) => (s === 'outage' ? 'danger' : s === 'degraded' ? 'warning' : s === 'maintenance' ? 'neutral' : 'success')

// publish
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
  if (!canPublish.value) return
  busy.value = true
  error.value = null
  try {
    const maintenance = form.kind === 'maintenance'
    const created = (await adminCall(() => api.POST('/admin/status/incidents', { body: {
      kind: form.kind, status: maintenance ? 'scheduled' : 'investigating', impact: form.impact, components: [...form.components],
      title_ar: form.title_ar.trim(), title_en: form.title_en.trim(), body_ar: form.body_ar.trim(), body_en: form.body_en.trim(),
      scheduled_start: maintenance ? new Date(form.scheduled_start).toISOString() : null,
      scheduled_end: maintenance ? new Date(form.scheduled_end).toISOString() : null,
    } }))).data
    items.value = [created, ...items.value]
    useToast().success(t('states.done.statusPublished'))
    Object.assign(form, { components: [], title_ar: '', title_en: '', body_ar: '', body_en: '', scheduled_start: '', scheduled_end: '' })
  } catch (e) {
    error.value = problem(e)
  } finally {
    busy.value = false
  }
}

// an update on one
const updating = ref<string | null>(null)
const upd = reactive({ status: '', impact: '' as '' | Incident['impact'], body_ar: '', body_en: '' })
const updError = ref<string | null>(null)
const updBusy = ref(false)
function startUpdate(i: Incident) {
  updating.value = i.id
  Object.assign(upd, { status: next(i), impact: '', body_ar: '', body_en: '' })
  updError.value = null
}
function next(i: Incident): string {
  const flow = i.kind === 'maintenance' ? ['scheduled', 'in_progress', 'completed'] : ['investigating', 'identified', 'monitoring', 'resolved']
  return flow[Math.min(flow.indexOf(i.status) + 1, flow.length - 1)]!
}
async function postUpdate(i: Incident) {
  updError.value = null
  updBusy.value = true
  try {
    const updated = (await adminCall(() => api.POST('/admin/status/incidents/{incident}/updates', { params: { path: { incident: i.id } }, body: {
      status: upd.status as Incident['status'], body_ar: upd.body_ar.trim(), body_en: upd.body_en.trim(), ...(upd.impact ? { impact: upd.impact } : {}),
    } }))).data
    items.value = items.value.map((x) => (x.id === i.id ? updated : x))
    updating.value = null
    useToast().success(t('states.done.statusUpdated'))
  } catch (e) {
    updError.value = problem(e)
  } finally {
    updBusy.value = false
  }
}
const statuses = (i: Incident) => (i.kind === 'maintenance' ? ['scheduled', 'in_progress', 'completed'] : ['investigating', 'identified', 'monitoring', 'resolved'])
const open = (i: Incident) => !i.resolved_at

const IMPACTS = ['none', 'minor', 'major', 'critical'] as const
const kindOptions = computed(() => (['incident', 'maintenance'] as const).map((k) => ({ value: k, label: t(`st.k.${k}`) })))
const impactOptions = computed(() => IMPACTS.map((o) => ({ value: o, label: t(`st.i.${o}`) })))
const updImpactOptions = computed(() => [{ value: '', label: t('st.sameImpact') }, ...impactOptions.value])
function toggleComponent(c: Component, on: boolean) {
  form.components = on ? [...form.components.filter((x) => x !== c), c] : form.components.filter((x) => x !== c)
}
</script>

<template>
  <UiPage>
    <UiPageHeader :title="t('nav.status')" :subtitle="t('st.sub')">
      <template #actions>
        <a href="https://status.trikhq.cloud" target="_blank" rel="noopener" class="relative inline-flex h-9 items-center gap-1.5 rounded-control px-2 text-sm font-semibold text-indigo hit-44 hover:underline">
          <bdi dir="ltr">status.trikhq.cloud</bdi><UiIcon name="externalLink" :size="16" /><span class="sr-only">{{ t('ui.newTab') }}</span>
        </a>
      </template>
    </UiPageHeader>

    <HqDetailSkeleton v-if="!ready" />
    <div v-else class="flex flex-col gap-4">
      <!-- the list didn't load: say so, but keep the form (an incident may still need publishing) -->
      <UiCard v-if="failed"><UiErrorState compact :message="t('states.error.status')" :retrying="loading" @retry="load" /></UiCard>
      <UiCard v-else :title="t('st.signals')" :description="t('st.signalsHint')">
        <ul class="grid gap-2 sm:grid-cols-2">
          <li v-for="c in COMPONENTS" :key="c" class="flex items-center justify-between gap-3 rounded-xl bg-paper px-3 py-2 text-sm">
            <span class="min-w-0">{{ t(`st.c.${c}`) }}</span><UiBadge :tone="stateTone(computedStates[c])">{{ t(`st.s.${computedStates[c] ?? 'operational'}`) }}</UiBadge>
          </li>
        </ul>
      </UiCard>

      <UiCard :title="t('st.publish')" :description="t('states.status.publishHint')">
        <form class="grid gap-4 md:grid-cols-2" @submit.prevent="publish">
          <UiSelect v-model="form.kind" :label="t('st.kind')" :options="kindOptions" />
          <UiSelect v-model="form.impact" :label="t('st.impact')" :options="impactOptions" />
          <fieldset class="md:col-span-2">
            <legend class="text-sm font-semibold">{{ t('st.components') }}</legend>
            <div class="mt-2 grid gap-x-6 gap-y-3 sm:grid-cols-2 lg:grid-cols-4">
              <UiCheckbox v-for="c in COMPONENTS" :key="c" :model-value="form.components.includes(c)" :label="t(`st.c.${c}`)" @update:model-value="(on: boolean) => toggleComponent(c, on)" />
            </div>
          </fieldset>
          <UiInput v-model="form.title_ar" :label="t('st.titleAr')" dir="rtl" />
          <UiInput v-model="form.title_en" :label="t('st.titleEn')" dir="ltr" />
          <UiInput v-model="form.body_ar" :label="t('st.bodyAr')" dir="rtl" />
          <UiInput v-model="form.body_en" :label="t('st.bodyEn')" dir="ltr" />
          <template v-if="form.kind === 'maintenance'">
            <HqDateTimeField v-model="form.scheduled_start" :label="t('st.from')" />
            <HqDateTimeField v-model="form.scheduled_end" :label="t('st.to')" />
          </template>
          <UiAlert v-if="error" tone="danger" live="assertive" class="md:col-span-2">{{ error }}</UiAlert>
          <div class="flex justify-end md:col-span-2"><UiButton type="submit" :variant="form.kind === 'incident' ? 'danger' : 'primary'" :loading="busy" :disabled="!canPublish">{{ t('st.publishBtn') }}</UiButton></div>
        </form>
      </UiCard>

      <UiCard v-if="!items.length && !failed"><UiEmptyState compact icon="globe" :title="t('st.none')" :body="t('states.empty.statusBody')" /></UiCard>
      <ul v-else-if="items.length" class="flex flex-col gap-3" :aria-label="t('states.status.published')">
        <li v-for="i in items" :key="i.id" class="rounded-card border bg-surface p-5" :class="open(i) && i.kind === 'incident' ? 'border-danger' : 'border-line'">
          <div class="flex flex-wrap items-center gap-2">
            <UiBadge :tone="i.kind === 'incident' ? 'danger' : 'neutral'">{{ t(`st.k.${i.kind}`) }}</UiBadge>
            <UiBadge :tone="open(i) ? 'warning' : 'success'">{{ t(`st.st.${i.status}`) }}</UiBadge>
            <span class="min-w-0 text-sm text-muted">{{ t(`st.i.${i.impact}`) }} · {{ i.components.map((c) => t(`st.c.${c}`)).join(t('states.listSep')) }}</span>
            <UiButton v-if="open(i) && updating !== i.id" class="ms-auto" size="sm" variant="secondary" @click="startUpdate(i)">{{ t('st.update') }}</UiButton>
          </div>
          <p class="mt-2 font-semibold break-words" dir="rtl" lang="ar">{{ i.title.ar }}</p>
          <p class="font-semibold break-words" dir="ltr" lang="en">{{ i.title.en }}</p>
          <p v-if="i.scheduled_start" class="mt-1 text-sm text-muted">{{ t('st.window', { from: ago(i.scheduled_start), to: ago(i.scheduled_end) }) }}</p>

          <form v-if="updating === i.id" class="mt-3 grid gap-4 rounded-xl bg-paper p-3 md:grid-cols-2" @submit.prevent="postUpdate(i)">
            <UiSelect v-model="upd.status" :label="t('st.newStatus')" :options="statuses(i).map((s) => ({ value: s, label: t(`st.st.${s}`) }))" />
            <UiSelect v-model="upd.impact" :label="t('st.impact')" :options="updImpactOptions" />
            <UiInput v-model="upd.body_ar" :label="t('st.bodyAr')" dir="rtl" />
            <UiInput v-model="upd.body_en" :label="t('st.bodyEn')" dir="ltr" />
            <UiAlert v-if="updError" tone="danger" live="assertive" class="md:col-span-2">{{ updError }}</UiAlert>
            <div class="flex flex-wrap justify-end gap-2 md:col-span-2">
              <UiButton variant="ghost" @click="updating = null">{{ t('workspace.cancel') }}</UiButton>
              <UiButton type="submit" :loading="updBusy" :disabled="upd.body_ar.trim().length < 3 || upd.body_en.trim().length < 3">{{ t('st.post') }}</UiButton>
            </div>
          </form>

          <ol class="mt-3 border-s-2 border-line ps-4 text-sm">
            <li v-for="(u, n) in i.updates" :key="n" class="py-1">
              <span class="font-semibold">{{ t(`st.st.${u.status}`) }}</span> <span class="text-muted">· {{ ago(u.at) }} · <span dir="auto">{{ u.by }}</span></span>
              <p class="break-words" dir="rtl" lang="ar">{{ u.body.ar }}</p><p class="break-words" dir="ltr" lang="en">{{ u.body.en }}</p>
            </li>
          </ol>
        </li>
      </ul>
    </div>
  </UiPage>
</template>
