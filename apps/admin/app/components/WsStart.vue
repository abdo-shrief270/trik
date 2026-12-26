<script setup lang="ts">
import type { components } from '~/types/api'
import type { ActionInput } from '~/components/ActionDialog.vue'
import { buildHelpUrl } from '../../../web/app/utils/help'

/**
 * "Start a shop": everything a new shop needs turned on in one go, what the shop still has to do (the steps of its own home
 * page, from the same source), and what this server can't do yet. The API keeps the set and says why a feature stays off.
 */
const props = defineProps<{ ws: components['schemas']['AdminWorkspace'] }>()
const emit = defineEmits<{ changed: []; go: [tab: 'features'] }>()
const { t, locale } = useI18n()
const session = useAdminSession()
const api = useAdminApi()
const w = useFeatureWords()
const toast = useToast()
const { start, failed, load, items, askWhatsApp } = useShopStart(() => props.ws.id)

const store = ref<StartStore>('easyorders')
watch(start, (s) => { if (s) store.value = s.store })
onMounted(() => { load(); w.loadPlans() })
const storeChips = computed(() => START_STORES.map((id) => ({ id, label: t(`start.stores.${id}`) })))

const set = computed(() => startSet(start.value?.features ?? [], store.value))
const groups = computed(() => startGroups(set.value))
const standing = computed(() => startStanding(set.value))
const name = (f: StartFeature) => (f.feature === 'own_meta_app' ? t('start.ownMetaApp') : w.name(f.feature))
/** What the last press did: null before one, and after everything is on. */
const attempt = ref<{ turnedOn: number } | null>(null)
const problem = (f: StartFeature) => !f.on && !!f.why
const line = (f: StartFeature) => {
  if (problem(f)) return t(`start.why.${f.why}`, { feature: f.why === 'needs' ? w.name(f.detail ?? '') : '', reason: f.reason ?? '' })
  const what = t(`start.what.${f.feature}`)
  if (f.on && f.ends_at) return `${what} · ${t('start.until', { day: w.day(f.ends_at, 'short') })}`
  return f.paused && !f.on ? `${what} · ${t('start.paused')}` : what
}

const steps = computed(() => shownSteps(start.value?.steps ?? [], set.value))
const oneClick = computed(() => start.value?.connections.some((c) => c.id === 'whatsapp_onboarding' && c.ready) ?? false)
const guide = (id: string) => stepGuide(id as StartStep['id'], store.value, oneClick.value)
const checklist = computed(() => items(steps.value, standing.value.started, (s) => !!guide(s.id)))
const allDone = computed(() => steps.value.every((s) => s.state === 'done'))
const ready = computed(() => standing.value.ready && stepsReady(steps.value))
const missing = computed(() => notYet(start.value?.connections ?? []))
/** Once the features are on, what the shop still has to do is what staff come here for. */
const shopFirst = computed(() => standing.value.ready)

const help = `${String(useRuntimeConfig().public.siteUrl).replace(/\/+$/, '')}/help`
/** The step's one button: ask WhatsApp what Trik doesn't know, or the guide to send. */
async function act(step: { id: string }) {
  if (steps.value.find((s) => s.id === step.id)?.state !== 'unknown') return copyGuide(step)
  try { await askWhatsApp() } catch { toast.error(t('errors.generic')) }
}
async function copyGuide(step: { id: string }) {
  const topic = guide(step.id)
  if (!topic) return
  try { await navigator.clipboard.writeText(buildHelpUrl(help, topic, locale.value)); toast.success(t('start.guideCopied')) } catch { toast.error(t('states.copyFailed')) }
}

const mayTurnOn = computed(() => session.can('platform.flags.manage'))
const left = computed(() => standing.value.left)
const button = computed(() => {
  const n = left.value.length
  if (attempt.value) return n === 1 ? t('start.retryOne', { feature: name(left.value[0]!) }) : t('start.retryMany', { features: w.count('features', n) })
  return n === standing.value.total ? t('start.turnOnAll', { n: w.num(n) }) : t('start.turnOnLeft', { features: w.count('features', n) })
})
const asking = ref(false)
async function turnOn({ reason }: ActionInput) {
  const args = { params: { path: { workspace: props.ws.id } }, body: { store: store.value, reason } }
  const done = (await adminCall(() => api.POST('/admin/workspaces/{workspace}/start', args))).data
  start.value = done
  attempt.value = done.result.not_on.length ? { turnedOn: done.result.turned_on.length } : null
  if (!attempt.value) toast.success(t('start.done', { shop: props.ws.name }))
  emit('changed')
}
/** What came of it is at the top of the tab, and the button was at the end of a long list. */
const top = ref<HTMLElement | null>(null)
function finished() {
  asking.value = false
  void nextTick(() => top.value?.scrollIntoView({ block: 'nearest' }))
}
</script>

<template>
  <WsTab>
    <UiErrorState v-if="failed && !start" compact :message="t('start.failed')" @retry="load" />
    <div v-else-if="!start" aria-busy="true"><span class="sr-only">{{ t('ui.loading') }}</span><UiSkeletonRows shape="table" :rows="8" /></div>
    <template v-else>
      <div ref="top" class="-mb-4 scroll-mt-5" aria-hidden="true" />
      <UiAlert v-if="attempt && standing.off" tone="danger" live="assertive" :title="attempt.turnedOn ? t('start.someTitle', { on: w.count('features', attempt.turnedOn), off: w.num(standing.off) }) : t('start.stillOff', { features: w.count('features', standing.off) })">{{ t('start.someBody') }}</UiAlert>
      <UiAlert v-else-if="ready" tone="success" :title="t('start.ready')">{{ t(allDone ? 'start.readyBody' : 'start.readyBodyOptional') }}</UiAlert>

      <HqCard :title="t('start.featuresTitle')" :class="shopFirst ? 'order-2' : ''" data-start-features>
        <template #end><UiChip :tone="standing.ready ? 'ok' : set.some(problem) ? 'bad' : 'mute'">{{ t('start.onOf', { n: w.num(standing.on), of: w.num(standing.total) }) }}</UiChip></template>
        <p class="text-caption text-muted">{{ t(standing.started ? 'start.featuresOn' : 'start.featuresSub') }}</p>

        <div v-if="left.length && !attempt && mayTurnOn" class="mt-3 rounded-card bg-surface-page px-3 py-2.5">
          <p class="mb-2 font-medium">{{ t('start.storeAsk') }}</p>
          <UiFilterChips v-model="store" wrap :label="t('start.storeAsk')" :chips="storeChips" />
        </div>

        <div class="mt-4 grid gap-x-8 gap-y-4 md:grid-cols-2">
          <section v-for="g in groups" :key="g.id" :class="g.id === 'confirm' ? 'md:row-span-2' : ''">
            <h3 class="border-b border-line pb-1.5 text-caption font-semibold text-muted">{{ t(`start.groups.${g.id}`) }}</h3>
            <ul class="divide-y divide-line-soft">
              <li v-for="f in g.items" :key="f.feature" :data-start-feature="f.feature" class="flex items-start gap-2.5 py-2">
                <span class="mt-0.5 grid size-5 shrink-0 place-items-center rounded-pill" :class="problem(f) ? 'bg-danger-bg text-danger' : f.on ? 'bg-success-bg text-success' : 'border border-line-strong text-muted'" aria-hidden="true">
                  <UiIcon v-if="problem(f)" name="x" :size="12" :stroke="3" /><UiIcon v-else-if="f.on" name="check" :size="12" :stroke="3" /><span v-else class="size-1.5 rounded-pill bg-current" />
                </span>
                <div class="min-w-0 flex-1">
                  <p class="font-medium">{{ name(f) }}<span class="sr-only"> ({{ t(f.on ? 'workspace.on' : 'workspace.off') }})</span></p>
                  <p class="text-caption break-words" :class="problem(f) ? 'text-danger' : 'text-muted'">{{ line(f) }}</p>
                </div>
                <UiButton v-if="f.why === 'emergency'" size="sm" variant="secondary" :to="`/features/${f.feature}`">{{ t('start.openFeature') }}</UiButton>
                <UiButton v-else-if="f.why === 'turned_off' || f.why === 'not_in_plan'" size="sm" variant="secondary" @click="emit('go', 'features')">{{ t('workspace.tabs.features') }}</UiButton>
              </li>
            </ul>
          </section>
        </div>
        <p class="mt-3 text-caption text-muted">{{ t('start.already') }}</p>

        <div v-if="left.length" class="mt-4 flex flex-wrap items-center gap-x-4 gap-y-2 border-t border-line pt-3.5 max-md:-mx-4 max-md:-mb-4 max-md:rounded-b-card max-md:bg-surface max-md:px-4 max-md:pb-3.5" :class="mayTurnOn ? 'max-md:sticky max-md:bottom-0' : ''">
          <UiButton v-if="mayTurnOn" class="max-md:h-11 max-md:w-full" data-start-turn-on @click="asking = true">{{ button }}</UiButton>
          <p class="min-w-0 flex-1 text-caption text-muted max-md:basis-full">{{ t(mayTurnOn ? 'start.asks' : 'start.notYours') }}</p>
        </div>
      </HqCard>

      <section class="rounded-card border border-line bg-surface px-4 py-3.5" :class="shopFirst ? 'order-1' : ''" data-start-steps>
        <UiChecklist :title="t('start.shopTitle')" :steps="checklist" @action="act" />
        <p class="mt-3 text-caption text-muted">{{ t('start.shopSub') }}</p>
      </section>
    </template>

    <template v-if="missing.length" #side>
      <HqCard :title="t('start.notYetTitle')" class="order-3" data-start-not-yet>
        <p class="text-caption text-muted">{{ t('start.notYetSub') }}</p>
        <ul class="mt-2 divide-y divide-line-soft">
          <li v-for="id in missing" :key="id" class="py-2.5 last:pb-0">
            <p class="font-medium">{{ t(`start.notYet.${id}.name`) }}</p>
            <p class="text-caption text-muted">{{ t(`start.notYet.${id}.why`) }}</p>
            <p v-if="id === 'whatsapp_onboarding' || id === 'payments'" class="mt-0.5 text-caption"><span class="font-medium">{{ t('start.instead') }}</span> {{ t(`start.notYet.${id}.instead`) }}</p>
          </li>
        </ul>
      </HqCard>
    </template>

    <ActionDialog v-if="asking" :title="t('start.dialogTitle', { features: w.count('features', left.length) })" :submit="t('start.dialogSubmit')" :target="ws.name" :description="t('start.dialogBody')" resend :run="turnOn" @close="asking = false" @done="finished" @stale="load">
      <ul class="flex flex-wrap gap-1.5"><li v-for="f in left" :key="f.feature"><UiChip>{{ name(f) }}</UiChip></li></ul>
    </ActionDialog>
  </WsTab>
</template>
