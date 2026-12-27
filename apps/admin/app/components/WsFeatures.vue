<script setup lang="ts">
import type { components } from '~/types/api'
import type { FeatureFlag } from '~/utils/features'

/**
 * One workspace's features (H25): on or off now, and why (the rule the API says decided it), with an override for this
 * workspace only: on, off or back to the rules, with an optional end. Only an emergency off beats an override.
 */
const props = defineProps<{ ws: components['schemas']['AdminWorkspace'] }>()
const emit = defineEmits<{ changed: [] }>()
const { t } = useI18n()
const session = useAdminSession()
const api = useAdminApi()
const w = useFeatureWords()
const flags = ref<FeatureFlag[] | null>(null)
const failed = ref(false)
async function load(how?: unknown) {
  const quiet = how === 'quiet' // a live change: what is on the screen stays there meanwhile
  failed.value = false
  try {
    flags.value = (await adminCall(() => api.GET('/admin/workspaces/{workspace}/features', { params: { path: { workspace: props.ws.id } } }))).data
  } catch {
    if (!quiet) failed.value = true
  }
}
useLive('features', () => load('quiet'))
onMounted(() => { load(); w.loadPlans() })
const mayChange = computed(() => session.can('platform.flags.manage'))

const q = ref('')
const which = ref('')
const area = ref('')
const all = computed(() => flags.value ?? [])
const chips = computed(() => [
  { id: '', label: t('ff.all'), count: all.value.length }, { id: 'on', label: t('workspace.on'), count: all.value.filter((f) => f.enabled).length },
  { id: 'off', label: t('workspace.off'), count: all.value.filter((f) => !f.enabled).length }, { id: 'override', label: t('wf.overridden'), count: all.value.filter((f) => f.source === 'override').length },
])
const areas = computed(() => groupByArea(all.value).map((g) => ({ value: g.id, label: t(`ff.areas.${g.id}`) })))
const shown = computed(() => {
  const s = q.value.trim().toLocaleLowerCase()
  return all.value.filter((f) => (!s || f.feature.includes(s) || w.name(f.feature).toLocaleLowerCase().includes(s)) && (!area.value || featureArea(f.feature) === area.value)
    && (which.value !== 'on' || f.enabled) && (which.value !== 'off' || !f.enabled) && (which.value !== 'override' || f.source === 'override'))
})
const groups = computed(() => groupByArea(shown.value))
/** Turned on here, but the whole app has it stopped. */
const beaten = computed(() => all.value.filter((f) => f.rule === 'emergency'))
const overrideText = (f: FeatureFlag) => (f.source !== 'override' ? t('wf.follows') : overrideOn(f) === null ? t('wf.set') : f.ends_at ? t(overrideOn(f) ? 'wf.onUntil' : 'wf.offUntil', { day: w.day(f.ends_at, 'short') }) : t(overrideOn(f) ? 'workspace.on' : 'workspace.off'))
/** What the override says: known when it is the rule that decided; behind an emergency off or a missing need the API gives only that there is one. */
function overrideOn(f: FeatureFlag): boolean | null {
  return f.rule === 'override' || f.rule === undefined ? f.enabled : null
}

const picked = ref<string | null>(null)
const panel = ref(false)
const flag = computed(() => all.value.find((f) => f.feature === picked.value) ?? null)
const form = reactive({ choice: 'rules', ends: '', reason: '' })
const busy = ref(false)
const error = ref<string | null>(null)
function open(f: FeatureFlag) {
  picked.value = f.feature
  const on = f.source === 'override' ? overrideOn(f) : null
  // an override that decides nothing right now: what it says is not known, so nothing is marked as if it were
  Object.assign(form, { choice: f.source !== 'override' ? 'rules' : on === null ? '' : on ? 'on' : 'off', ends: toCairoInput(f.ends_at), reason: '' })
  error.value = null
  panel.value = true
}
const choices = computed(() => [
  { value: 'rules', label: t('wf.rules'), hint: t('wf.rulesHint') },
  { value: 'on', label: t('workspace.on'), hint: t('wf.whatever') },
  { value: 'off', label: t('workspace.off'), hint: t('wf.whatever') },
])
const ends = computed(() => (form.ends ? fromCairoInput(form.ends) : null))
const endsError = computed(() => (form.ends && (!ends.value || Date.parse(ends.value) < Date.now()) ? t('ff.problems.atPast') : undefined))
const same = computed(() => {
  const f = flag.value
  if (!f || !form.choice) return true
  if (form.choice === 'rules') return f.source !== 'override'
  return f.source === 'override' && overrideOn(f) === (form.choice === 'on') && form.ends === toCairoInput(f.ends_at)
})
const ready = computed(() => !same.value && !endsError.value && form.reason.trim().length >= 3)
async function save() {
  if (!ready.value || busy.value || !flag.value) return
  busy.value = true
  error.value = null
  // what is sent is fixed now: another feature can be opened while this one is being saved, or while a code is asked for
  const feature = flag.value.feature
  const enabled = form.choice === 'rules' ? null : form.choice === 'on'
  const args = { params: { path: { workspace: props.ws.id, feature } }, body: { enabled, reason: form.reason.trim(), ...(enabled === null ? {} : { ends_at: ends.value }) } }
  try {
    flags.value = (await adminCall(() => api.PUT('/admin/workspaces/{workspace}/features/{feature}', args))).data
    useToast().success(t('wf.saved', { feature: w.name(feature) }))
    if (picked.value === feature && flag.value) open(flag.value)
    emit('changed')
  } catch (e) {
    if (picked.value !== feature) useToast().error(`${w.name(feature)}: ${t('errors.generic')}`)
    else if (e instanceof ApiError && (e.status === 0 || e.status >= 500)) error.value = t('actions.unsure')
    else error.value = e instanceof ApiError ? w.explain(e.problem) ?? Object.values(e.problem.errors ?? {})[0]?.[0] ?? e.problem.detail ?? t('errors.generic') : t('errors.generic')
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <WsTab v-model:open="panel" :panel-label="t('wf.title')">
    <template #bar>
      <HqFilterBar :label="t('ff.filters')">
        <UiSearchField v-model="q" class="w-full md:w-72" :label="t('ff.search')" :placeholder="t('ff.search')" />
        <UiFilterChips v-model="which" :label="t('wf.now')" :chips="chips" class="max-w-full" />
        <HqFilter v-model="area" :label="t('ff.area')" :options="areas" />
        <template v-if="flags" #end>{{ t('wf.count', { on: w.num(all.filter((f) => f.enabled).length), n: w.num(all.length) }) }}</template>
      </HqFilterBar>
    </template>

    <UiErrorState v-if="failed" compact :message="t('states.error.list')" @retry="load" />
    <div v-else-if="!flags" aria-busy="true"><span class="sr-only">{{ t('ui.loading') }}</span><UiSkeletonRows shape="table" :rows="8" /></div>
    <template v-else>
      <UiAlert v-if="ws.lab" tone="warning">{{ t('wf.lab') }}</UiAlert>
      <UiAlert v-if="beaten.length" tone="danger">{{ t('wf.beaten', { list: beaten.map((f) => w.name(f.feature)).join(t('states.listSep')) }) }}</UiAlert>
      <UiEmptyState v-if="!shown.length" variant="filtered" :title="t('ff.none')" :body="t('ff.noneBody')"><UiButton variant="secondary" @click="q = ''; which = ''; area = ''">{{ t('states.empty.clearFilter') }}</UiButton></UiEmptyState>
      <section v-for="g in groups" v-else :key="g.id" class="rounded-card border border-line">
        <h2 class="border-b border-line bg-surface-page px-4 py-2 font-semibold">{{ t(`ff.areas.${g.id}`) }} <span class="text-caption font-normal text-muted">{{ t('wf.onOf', { on: w.num(g.rows.filter((f) => f.enabled).length), n: w.num(g.rows.length) }) }}</span></h2>
        <ul>
          <li v-for="f in g.rows" :key="f.feature" :data-row-key="f.feature" class="border-b border-line-soft last:border-0">
            <button type="button" class="grid w-full grid-cols-[minmax(0,1fr)_auto] items-center gap-x-4 gap-y-1 px-4 py-2.5 text-start hover:bg-surface-hover md:grid-cols-[minmax(0,1.2fr)_3rem_minmax(0,1.6fr)_11rem]" :class="picked === f.feature ? 'bg-surface-selected' : ''" :aria-current="picked === f.feature ? 'true' : undefined" @click="open(f)">
              <span class="min-w-0"><span class="block font-semibold">{{ w.name(f.feature) }}</span><HqCode :value="f.feature" /></span>
              <span><UiChip :tone="f.rule === 'emergency' ? 'bad' : f.enabled ? 'ok' : 'mute'">{{ t(f.enabled ? 'workspace.on' : 'workspace.off') }}</UiChip></span>
              <span class="min-w-0 max-md:col-span-2">{{ w.why(f) }}<span v-if="f.reason" class="block text-caption break-words text-muted"><bdi>“{{ f.reason }}”</bdi></span></span>
              <span class="flex items-center justify-end gap-2 max-md:hidden"><UiChip v-if="f.source === 'override'" tone="info">{{ overrideText(f) }}</UiChip><span v-else class="text-caption text-muted">{{ overrideText(f) }}</span><span v-if="mayChange" class="text-caption font-medium text-indigo">{{ t(f.source === 'override' ? 'wf.edit' : 'wf.override') }}</span></span>
            </button>
          </li>
        </ul>
      </section>
      <p class="text-caption text-muted">{{ t('wf.hint') }}</p>
    </template>

    <template v-if="flag" #panel>
      <UiEndPanel :title="w.name(flag.feature)" @close="picked = null">
        <template #subtitle><span class="flex flex-wrap gap-1.5"><HqCode :value="flag.feature" /><UiChip :tone="flag.enabled ? 'ok' : 'mute'">{{ t(flag.enabled ? 'workspace.on' : 'workspace.off') }}</UiChip></span></template>
        <UiEndPanelSection :title="t(flag.enabled ? 'wf.whyOn' : 'wf.whyOff')">
          <p class="font-medium">{{ w.why(flag) }}</p>
          <p v-if="flag.reason" class="mt-1 text-caption text-muted"><bdi>“{{ flag.reason }}”</bdi></p>
          <p v-if="flag.ends_at" class="mt-1 text-caption text-muted">{{ t('wf.until', { when: w.when(flag.ends_at) }) }}</p>
          <p class="mt-2 text-caption text-muted">{{ t('ff.order') }}</p>
        </UiEndPanelSection>
        <UiEndPanelSection v-if="mayChange" :title="t('wf.title')">
          <form class="flex flex-col gap-3" @submit.prevent="save">
            <HqChoices v-model="form.choice" :label="t('wf.title')" :options="choices" />
            <p v-if="!form.choice" class="text-caption text-muted">{{ t('wf.unknown') }}</p>
            <UiAlert v-if="flag.rule === 'emergency'" tone="warning">{{ t('wf.stopped') }}</UiAlert>
            <UiAlert v-else-if="flag.rule === 'needs' && form.choice === 'on'" tone="warning">{{ t('wf.needsOff', { feature: w.name(flag.detail ?? '') }) }}</UiAlert>
            <HqDateTimeField v-if="form.choice === 'on' || form.choice === 'off'" v-model="form.ends" :label="t('wf.ends')" :hint="t('wf.endsHint')" :error="endsError" />
            <UiTextarea v-model="form.reason" :label="t('actions.reason')" :hint="t('workspace.reasonHint')" :rows="2" :maxlength="500" dir="auto" />
            <UiAlert v-if="error" tone="danger" live="assertive">{{ error }}</UiAlert>
            <UiButton type="submit" block :loading="busy" :disabled="!ready">{{ t('wf.save') }}</UiButton>
          </form>
        </UiEndPanelSection>
        <NuxtLink :to="`/features/${flag.feature}`" class="text-caption font-medium text-indigo hover:underline">{{ t('wf.openFeature') }}</NuxtLink>
      </UiEndPanel>
    </template>
  </WsTab>
</template>
