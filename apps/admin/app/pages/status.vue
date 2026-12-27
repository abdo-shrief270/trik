<script setup lang="ts">
import type { components } from '~/types/api'

/** The public status page (#440): what the signals say now, and the incidents and maintenance staff publish. */
type Incident = components['schemas']['AdminStatusIncident']
type Computed = Record<string, string>

const COMPONENTS = ['website', 'web_app', 'api', 'whatsapp_receiving', 'whatsapp_sending', 'store_sync', 'realtime', 'email'] as const
const { t, locale } = useI18n()
const api = useAdminApi()
useHead({ title: () => `${t('nav.status')} · Trik HQ` })

const items = ref<Incident[]>([])
const computedStates = ref<Computed>({})
const failed = ref(false)
const loading = ref(true)
const ready = ref(false) // the first answer arrived (or failed): the skeleton is over, and a retry never hides a form being typed in
const { when } = useWhen()
const desk = useDesk()
async function load(how?: unknown) {
  const quiet = how === 'quiet' // a live change: what is on the screen stays there meanwhile
  if (!quiet) loading.value = true
  try {
    const res = await adminCall(() => api.GET('/admin/status/incidents'))
    items.value = res.data
    computedStates.value = res.computed as Computed
    failed.value = false
  } catch {
    if (!quiet) failed.value = true
  } finally {
    loading.value = false
    ready.value = true
  }
}
useLive('status', () => load('quiet'))
onMounted(load)
const stateTone = (s?: string) => (s === 'outage' ? 'bad' : s === 'degraded' ? 'warn' : s === 'maintenance' ? 'mute' : 'ok')
/** What sellers see: the worse of the signals and what staff published (the API's own rule for an open incident or running maintenance). */
const shownStates = computed(() => publicStates(computedStates.value, items.value, COMPONENTS))

// an update on one
const problem = (e: unknown) => (e instanceof ApiError ? (Object.values(e.problem.errors ?? {})[0]?.[0] ?? e.problem.detail ?? t('errors.generic')) : t('errors.generic'))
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
  if (updBusy.value) return
  updError.value = null
  updBusy.value = true
  const body = { status: upd.status as Incident['status'], body_ar: upd.body_ar.trim(), body_en: upd.body_en.trim(), ...(upd.impact ? { impact: upd.impact } : {}) }
  try {
    const updated = (await adminCall(() => api.POST('/admin/status/incidents/{incident}/updates', { params: { path: { incident: i.id } }, body }))).data
    items.value = items.value.map((x) => (x.id === i.id ? updated : x))
    if (updating.value === i.id) updating.value = null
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
const impactOptions = computed(() => IMPACTS.map((o) => ({ value: o, label: t(`st.i.${o}`) })))
const updImpactOptions = computed(() => [{ value: '', label: t('st.sameImpact') }, ...impactOptions.value])
const current = computed(() => items.value.filter(open))
const earlier = computed(() => items.value.filter((i) => !open(i)))
const componentColumns = computed<HqColumn[]>(() => [
  { id: 'name', label: t('st.component'), primary: true },
  { id: 'shown', label: t('st.shown') },
  { id: 'signal', label: t('st.signalNow') },
])
const componentRows = computed(() => COMPONENTS.map((c) => ({ id: c, signal: computedStates.value[c] ?? 'operational', shown: shownStates.value[c]! })))
const earlierColumns = computed<HqColumn[]>(() => [
  { id: 'title', label: t('st.title'), primary: true },
  { id: 'components', label: t('st.components') },
  { id: 'status', label: t('workspaces.state') },
  { id: 'window', label: t('ann.windowCol'), class: 'text-muted' },
])
const list = (i: Incident) => i.components.map((c) => t(`st.c.${c}`)).join(t('states.listSep'))
const updateTone = (s: string) => (s === 'resolved' || s === 'completed' ? 'ok' : s === 'monitoring' || s === 'in_progress' ? 'info' : s === 'identified' ? 'warn' : 'mute')
const writing = ref(false)
function published(i: Incident) {
  items.value = [i, ...items.value]
  writing.value = false
}
</script>

<template>
  <UiFrame :title="t('nav.status')">
    <template #topbar><HqSub>{{ t('st.sub') }}</HqSub>
      <a href="https://status.trikhq.cloud" target="_blank" rel="noopener" class="relative ms-auto inline-flex h-7 items-center gap-1.5 rounded-control border border-outline bg-surface px-2.5 text-caption font-medium hit-44 hover:bg-surface-hover"><UiIcon name="externalLink" :size="14" />{{ t('st.openPublic') }}<span class="sr-only">{{ t('ui.newTab') }}</span></a>
    </template>
    <div v-if="!ready" class="px-gutter py-5"><HqDetailSkeleton /></div>
    <div v-else class="flex flex-col gap-4 px-gutter py-5">
      <!-- the list didn't load: say so, but the form beside it stays (an incident may still need publishing) -->
      <UiErrorState v-if="failed" compact :message="t('states.error.status')" :retrying="loading" @retry="load" />
      <template v-else>
        <HqCard :title="t('st.signals')" :sub="t('st.signalsHint')" flush>
          <div class="min-w-0">
            <HqTable :caption="t('st.signals')" :columns="componentColumns" :rows="componentRows" density="compact" class="md:rounded-none md:border-0">
              <template #phone="{ row }"><HqRow :title="t(`st.c.${row.id}`)" :lines="[row.shown !== row.signal && `${t('st.fromYours')} · ${t('st.signalNow')}: ${t(`st.s.${row.signal}`)}`]"><template #end><UiChip :tone="stateTone(row.shown)">{{ t(`st.s.${row.shown}`) }}</UiChip></template></HqRow></template>
              <template #cell-name="{ row }">{{ t(`st.c.${row.id}`) }}</template>
              <template #cell-shown="{ row }"><UiChip :tone="stateTone(row.shown)">{{ t(`st.s.${row.shown}`) }}</UiChip><span v-if="row.shown !== row.signal" class="ms-1.5 text-caption text-muted">{{ t('st.fromYours') }}</span></template>
              <template #cell-signal="{ row }"><UiChip :tone="stateTone(row.signal)">{{ t(`st.s.${row.signal}`) }}</UiChip></template>
            </HqTable>
          </div>
        </HqCard>
        <h2 class="text-title font-semibold">{{ t('states.status.published') }}</h2>
        <UiEmptyState v-if="!current.length" compact variant="done" class="rounded-card border border-line" :title="t('st.noneOpen')" :body="t('states.empty.statusBody')" />
        <article v-for="i in current" :key="i.id" class="rounded-card border bg-surface p-4" :class="i.kind === 'incident' ? 'border-danger/40' : 'border-line'">
          <header class="flex flex-wrap items-start gap-2">
            <div class="min-w-0 flex-1 max-md:basis-full"><h3 class="font-semibold break-words"><bdi dir="ltr" lang="en">{{ i.title.en }}</bdi></h3><p class="break-words text-muted"><bdi dir="rtl" lang="ar">{{ i.title.ar }}</bdi></p><p class="mt-0.5 text-caption text-muted">{{ list(i) }} · {{ i.scheduled_start ? t('st.window', { from: when(i.scheduled_start), to: when(i.scheduled_end) }) : t('st.since', { when: when(i.started_at) }) }}</p></div>
            <UiChip :tone="i.kind === 'incident' ? 'warn' : 'mute'">{{ t(`st.k.${i.kind}`) }} · {{ t(`st.i.${i.impact}`) }}</UiChip><UiChip :tone="updateTone(i.status)">{{ t(`st.st.${i.status}`) }}</UiChip>
          </header>
          <ol class="mt-3 divide-y divide-line-soft border-t border-line-soft">
            <li v-for="(u, n) in i.updates" :key="n" class="flex flex-col gap-x-4 gap-y-1 py-2.5 md:flex-row">
              <span class="shrink-0 md:w-28"><UiChip :tone="updateTone(u.status)">{{ t(`st.st.${u.status}`) }}</UiChip></span>
              <div class="min-w-0 flex-1"><p class="break-words"><bdi dir="ltr" lang="en">{{ u.body.en }}</bdi></p><p class="break-words text-muted"><bdi dir="rtl" lang="ar">{{ u.body.ar }}</bdi></p><p class="text-caption text-muted">{{ when(u.at) }} · <HqPerson :name="u.by" plain /></p></div>
            </li>
          </ol>
          <form v-if="updating === i.id" class="mt-3 grid gap-3 border-t border-line pt-3 md:grid-cols-2" @submit.prevent="postUpdate(i)">
            <UiSelect v-model="upd.status" :label="t('st.newStatus')" :options="statuses(i).map((s) => ({ value: s, label: t(`st.st.${s}`) }))" />
            <UiSelect v-model="upd.impact" :label="t('st.impact')" :options="updImpactOptions" />
            <UiTextarea v-model="upd.body_en" :label="t('st.bodyEn')" :rows="2" dir="ltr" />
            <UiTextarea v-model="upd.body_ar" :label="t('st.bodyAr')" :rows="2" dir="rtl" />
            <UiAlert v-if="updError" tone="danger" live="assertive" class="md:col-span-2">{{ updError }}</UiAlert>
            <div class="flex flex-wrap justify-end gap-2 md:col-span-2"><UiButton variant="secondary" @click="updating = null">{{ t('workspace.cancel') }}</UiButton><UiButton type="submit" :loading="updBusy" :disabled="upd.body_ar.trim().length < 3 || upd.body_en.trim().length < 3">{{ t('st.post') }}</UiButton></div>
          </form>
          <UiButton v-else class="mt-1" size="sm" variant="secondary" @click="startUpdate(i)">{{ t('st.update') }}</UiButton>
        </article>
        <HqCard v-if="earlier.length" :title="t('st.earlier')" flush>
          <div class="min-w-0">
            <HqTable :caption="t('st.earlier')" :columns="earlierColumns" :rows="earlier" class="md:rounded-none md:border-0">
              <template #phone="{ row }"><HqRow :lines="[[list(row), when(row.scheduled_start ?? row.started_at), t('ann.to', { when: when(row.resolved_at) })]]"><template #title><details><summary class="cursor-pointer break-words">{{ locale === 'ar' ? row.title.ar : row.title.en }}</summary><ol class="mt-1.5 flex flex-col gap-1.5 text-caption font-normal text-muted"><li v-for="(u, n) in row.updates" :key="n">{{ t(`st.st.${u.status}`) }} · {{ when(u.at) }} · {{ locale === 'ar' ? u.body.ar : u.body.en }}</li></ol></details></template><template #end><UiChip :tone="updateTone(row.status)">{{ t(`st.st.${row.status}`) }}</UiChip></template></HqRow></template>
              <template #cell-title="{ row }"><details><summary class="cursor-pointer break-words">{{ locale === 'ar' ? row.title.ar : row.title.en }}</summary><ol class="mt-1.5 flex flex-col gap-1.5 text-caption font-normal text-muted"><li v-for="(u, n) in row.updates" :key="n">{{ t(`st.st.${u.status}`) }} · {{ when(u.at) }} · {{ locale === 'ar' ? u.body.ar : u.body.en }}</li></ol></details></template>
              <template #cell-components="{ row }">{{ list(row) }}</template>
              <template #cell-status="{ row }"><UiChip :tone="updateTone(row.status)">{{ t(`st.st.${row.status}`) }}</UiChip></template>
              <template #cell-window="{ row }">{{ when(row.scheduled_start ?? row.started_at) }}<span class="block text-caption">{{ t('ann.to', { when: when(row.resolved_at) }) }}</span></template>
            </HqTable>
          </div>
        </HqCard>
      </template>
    </div>
    <UiBottomBar v-if="!desk && ready" :label="t('st.publish')"><UiButton @click="writing = true"><UiIcon name="plus" :size="16" />{{ t('st.publish') }}</UiButton></UiBottomBar>
    <template v-if="desk && ready" #aside><div class="p-3.5"><HqCard :title="t('st.publish')"><IncidentForm :components="COMPONENTS" @published="published" /></HqCard></div></template>
    <UiSheet v-model="writing" :title="t('st.publish')"><IncidentForm v-if="writing" :components="COMPONENTS" @published="published" /></UiSheet>
  </UiFrame>
</template>
