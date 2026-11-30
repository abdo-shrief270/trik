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
const ago = (iso?: string | null) => (iso ? relativeTime(iso, locale.value) : '–')
async function load() {
  try {
    const res = await adminCall(() => api.GET('/admin/status/incidents'))
    items.value = res.data
    computedStates.value = res.computed as Computed
  } catch {
    failed.value = true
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
const ready = computed(() => form.components.length > 0 && [form.title_ar, form.title_en, form.body_ar, form.body_en].every((x) => x.trim().length >= 3)
  && (form.kind === 'incident' || (form.scheduled_start && form.scheduled_end)))
const problem = (e: unknown) => (e instanceof ApiError ? (Object.values(e.problem.errors ?? {})[0]?.[0] ?? e.problem.detail ?? t('errors.generic')) : t('errors.generic'))
async function publish() {
  if (!ready.value) return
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
  try {
    const updated = (await adminCall(() => api.POST('/admin/status/incidents/{incident}/updates', { params: { path: { incident: i.id } }, body: {
      status: upd.status as Incident['status'], body_ar: upd.body_ar.trim(), body_en: upd.body_en.trim(), ...(upd.impact ? { impact: upd.impact } : {}),
    } }))).data
    items.value = items.value.map((x) => (x.id === i.id ? updated : x))
    updating.value = null
  } catch (e) {
    updError.value = problem(e)
  }
}
const statuses = (i: Incident) => (i.kind === 'maintenance' ? ['scheduled', 'in_progress', 'completed'] : ['investigating', 'identified', 'monitoring', 'resolved'])
const open = (i: Incident) => !i.resolved_at
</script>

<template>
  <div class="mx-auto max-w-5xl px-8 py-10">
    <div class="flex flex-wrap items-baseline gap-3">
      <h1 class="font-display text-3xl font-bold">{{ t('nav.status') }}</h1>
      <a href="https://status.trikhq.cloud" target="_blank" rel="noopener" class="ms-auto text-sm text-indigo-strong hover:underline" dir="ltr">status.trikhq.cloud ↗</a>
    </div>
    <p class="mt-2 text-muted">{{ t('st.sub') }}</p>
    <p v-if="failed" role="alert" class="mt-6 text-danger">{{ t('errors.generic') }}</p>

    <section class="mt-6 rounded-2xl border border-line bg-white p-5">
      <h2 class="font-display text-lg font-bold">{{ t('st.signals') }}</h2>
      <p class="mt-1 text-sm text-muted">{{ t('st.signalsHint') }}</p>
      <ul class="mt-3 grid gap-2 sm:grid-cols-2">
        <li v-for="c in COMPONENTS" :key="c" class="flex items-center justify-between rounded-xl bg-paper px-3 py-2 text-sm">
          <span>{{ t(`st.c.${c}`) }}</span><UiBadge :tone="stateTone(computedStates[c])">{{ t(`st.s.${computedStates[c] ?? 'operational'}`) }}</UiBadge>
        </li>
      </ul>
    </section>

    <section class="mt-4 rounded-2xl border border-line bg-white p-5">
      <h2 class="font-display text-lg font-bold">{{ t('st.publish') }}</h2>
      <form class="mt-3 grid gap-3 md:grid-cols-2" @submit.prevent="publish">
        <label class="flex flex-col gap-1 text-sm font-semibold">{{ t('st.kind') }}
          <select v-model="form.kind" class="rounded-xl border border-line bg-white px-3 py-2 font-normal">
            <option value="incident">{{ t('st.k.incident') }}</option><option value="maintenance">{{ t('st.k.maintenance') }}</option>
          </select>
        </label>
        <label class="flex flex-col gap-1 text-sm font-semibold">{{ t('st.impact') }}
          <select v-model="form.impact" class="rounded-xl border border-line bg-white px-3 py-2 font-normal">
            <option v-for="o in (['none', 'minor', 'major', 'critical'] as const)" :key="o" :value="o">{{ t(`st.i.${o}`) }}</option>
          </select>
        </label>
        <fieldset class="md:col-span-2">
          <legend class="text-sm font-semibold">{{ t('st.components') }}</legend>
          <div class="mt-1 flex flex-wrap gap-x-4 gap-y-1 text-sm">
            <label v-for="c in COMPONENTS" :key="c" class="flex items-center gap-1"><input v-model="form.components" type="checkbox" :value="c"> {{ t(`st.c.${c}`) }}</label>
          </div>
        </fieldset>
        <UiInput v-model="form.title_ar" :label="t('st.titleAr')" dir="rtl" />
        <UiInput v-model="form.title_en" :label="t('st.titleEn')" dir="ltr" />
        <UiInput v-model="form.body_ar" :label="t('st.bodyAr')" dir="rtl" />
        <UiInput v-model="form.body_en" :label="t('st.bodyEn')" dir="ltr" />
        <template v-if="form.kind === 'maintenance'">
          <label class="flex flex-col gap-1 text-sm font-semibold">{{ t('st.from') }}<input v-model="form.scheduled_start" type="datetime-local" class="rounded-xl border border-line px-3 py-2 font-normal"></label>
          <label class="flex flex-col gap-1 text-sm font-semibold">{{ t('st.to') }}<input v-model="form.scheduled_end" type="datetime-local" class="rounded-xl border border-line px-3 py-2 font-normal"></label>
        </template>
        <p v-if="error" role="alert" class="text-sm text-danger md:col-span-2">{{ error }}</p>
        <div class="flex justify-end md:col-span-2"><UiButton type="submit" :variant="form.kind === 'incident' ? 'danger' : 'primary'" :loading="busy" :disabled="!ready">{{ t('st.publishBtn') }}</UiButton></div>
      </form>
    </section>

    <ul class="mt-6 flex flex-col gap-3">
      <li v-for="i in items" :key="i.id" class="rounded-2xl border bg-white p-5" :class="open(i) && i.kind === 'incident' ? 'border-danger' : 'border-line'">
        <div class="flex flex-wrap items-center gap-2">
          <UiBadge :tone="i.kind === 'incident' ? 'danger' : 'neutral'">{{ t(`st.k.${i.kind}`) }}</UiBadge>
          <UiBadge :tone="open(i) ? 'warning' : 'success'">{{ t(`st.st.${i.status}`) }}</UiBadge>
          <span class="text-sm text-muted">{{ t(`st.i.${i.impact}`) }} · {{ i.components.map((c) => t(`st.c.${c}`)).join('، ') }}</span>
          <UiButton v-if="open(i) && updating !== i.id" class="ms-auto" size="sm" variant="secondary" @click="startUpdate(i)">{{ t('st.update') }}</UiButton>
        </div>
        <p class="mt-2 font-semibold" dir="rtl">{{ i.title.ar }}</p>
        <p class="font-semibold" dir="ltr">{{ i.title.en }}</p>
        <p v-if="i.scheduled_start" class="mt-1 text-sm text-muted">{{ t('st.window', { from: ago(i.scheduled_start), to: ago(i.scheduled_end) }) }}</p>

        <form v-if="updating === i.id" class="mt-3 grid gap-3 rounded-xl bg-paper p-3 md:grid-cols-2" @submit.prevent="postUpdate(i)">
          <label class="flex flex-col gap-1 text-sm font-semibold">{{ t('st.newStatus') }}
            <select v-model="upd.status" class="rounded-xl border border-line bg-white px-3 py-2 font-normal"><option v-for="s in statuses(i)" :key="s" :value="s">{{ t(`st.st.${s}`) }}</option></select>
          </label>
          <label class="flex flex-col gap-1 text-sm font-semibold">{{ t('st.impact') }}
            <select v-model="upd.impact" class="rounded-xl border border-line bg-white px-3 py-2 font-normal">
              <option value="">{{ t('st.sameImpact') }}</option><option v-for="o in (['none', 'minor', 'major', 'critical'] as const)" :key="o" :value="o">{{ t(`st.i.${o}`) }}</option>
            </select>
          </label>
          <UiInput v-model="upd.body_ar" :label="t('st.bodyAr')" dir="rtl" />
          <UiInput v-model="upd.body_en" :label="t('st.bodyEn')" dir="ltr" />
          <p v-if="updError" role="alert" class="text-sm text-danger md:col-span-2">{{ updError }}</p>
          <div class="flex justify-end gap-2 md:col-span-2">
            <UiButton variant="ghost" @click="updating = null">{{ t('workspace.cancel') }}</UiButton>
            <UiButton type="submit" :disabled="upd.body_ar.trim().length < 3 || upd.body_en.trim().length < 3">{{ t('st.post') }}</UiButton>
          </div>
        </form>

        <ol class="mt-3 border-s-2 border-line ps-4 text-sm">
          <li v-for="(u, n) in i.updates" :key="n" class="py-1">
            <span class="font-semibold">{{ t(`st.st.${u.status}`) }}</span> <span class="text-muted">· {{ ago(u.at) }} · <span dir="auto">{{ u.by }}</span></span>
            <p dir="rtl">{{ u.body.ar }}</p><p dir="ltr">{{ u.body.en }}</p>
          </li>
        </ol>
      </li>
      <li v-if="!items.length && !failed" class="rounded-2xl border border-line bg-white px-4 py-8 text-center text-muted">{{ t('st.none') }}</li>
    </ul>
  </div>
</template>
