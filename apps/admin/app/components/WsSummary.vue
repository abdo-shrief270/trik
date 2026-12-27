<script setup lang="ts">
import type { components } from '~/types/api'

/** A workspace at a glance (H3): orders, confirmations, sends and people, its connections, what happened last, its subscription, features and notes. */
type Workspace = components['schemas']['AdminWorkspace']
type Event = components['schemas']['AdminTimelineEvent']
const props = defineProps<{ ws: Workspace }>()
const emit = defineEmits<{ go: [tab: 'start' | 'channels' | 'billing' | 'features' | 'timeline' | 'members'] }>()
const { t, te, locale } = useI18n()
const api = useAdminApi()
const { when, ago, day, num } = useWhen()
const w = useFeatureWords()
const statusWord = useStatusWord()

const sent = computed(() => props.ws.numbers.reduce((s, n) => s + n.sent_24h, 0))
const failedSends = computed(() => props.ws.numbers.reduce((s, n) => s + n.failed_24h, 0))
const runs = computed(() => Object.values(props.ws.confirmations_30d ?? {}).reduce((s, n) => s + n, 0))
const no2fa = computed(() => props.ws.members.filter((m) => !m.two_factor).length)

// two small reads of their own: one that fails leaves its card out, and the rest of the page stands
const billing = ref<AdminBilling | null>(null)
const billingFailed = ref(false)
const events = ref<Event[] | null>(null)
const eventsFailed = ref(false)
function read(quiet = false) {
  const path = { path: { workspace: props.ws.id } }
  adminCall(() => api.GET('/admin/workspaces/{workspace}/billing', { params: path })).then((r) => (billing.value = r.data)).catch(() => (billingFailed.value = !quiet))
  adminCall(() => api.GET('/admin/workspaces/{workspace}/timeline', { params: path })).then((r) => (events.value = r.data.slice(0, 6))).catch(() => (eventsFailed.value = !quiet))
}
onMounted(() => {
  read()
  w.loadPlans()
})
useLive(['workspaces', 'billing', 'channels', 'features'], () => read(true), { gap: 10_000 })
const sub = computed(() => billing.value?.subscription ?? null)
const kind = (k: string) => (te(`timeline.kinds.${k}`) ? t(`timeline.kinds.${k}`) : k)
const connections = computed(() => [
  ...props.ws.numbers.map((n) => ({ id: n.id, name: n.verified_name ?? t('workspace.number'), sub: n.display_phone_number ?? '', status: n.status, last: n.last_message_at, failed: n.failed_24h })),
  ...props.ws.stores.map((s) => ({ id: s.id, name: s.name ?? s.shop_domain, sub: s.platform, status: s.status, last: s.last_webhook_at, failed: s.errors_7d })),
])
const columns = computed<HqColumn[]>(() => [
  { id: 'name', label: t('workspace.connection'), primary: true },
  { id: 'status', label: t('workspace.status') },
  { id: 'last', label: t('workspaces.lastActivity'), class: 'text-muted' },
])
// what differs from the rules first, then what is on: the four that say most about this workspace
const features = computed(() => [...props.ws.features].sort((a, b) => Number(b.source === 'override') - Number(a.source === 'override') || Number(b.enabled) - Number(a.enabled)).slice(0, 5))
</script>

<template>
  <WsTab>
    <div class="grid grid-cols-2 gap-3 md:grid-cols-4">
      <UiKpi :label="t('workspace.kpi.orders')" :value="ws.orders.last_30d" :hint="t('workspace.kpi.ordersHint', { cod: num(ws.orders.cod_30d), total: num(ws.orders.total) })" />
      <UiKpi :label="t('workspace.kpi.runs')" :value="runs" :hint="ws.confirmation?.enabled ? t('workspace.confirmationOnShort') : t('workspace.confirmationOff')" />
      <UiKpi :label="t('workspace.kpi.messages')" :value="sent" :tone="failedSends ? 'danger' : 'default'" :hint="sent ? t('workspace.kpi.failed', { p: formatPercent(failedSends / sent, locale) }) : t('workspace.kpi.noSends')" />
      <UiKpi :label="t('workspace.membersTitle')" :value="ws.members.length" :hint="no2fa ? t('workspace.kpi.no2fa', { n: num(no2fa) }) : t('workspace.kpi.all2fa')" />
    </div>

    <HqCard :title="t('workspace.tabs.channels')" flush>
      <template #end><button type="button" class="text-caption font-medium text-indigo hover:underline" @click="emit('go', 'channels')">{{ t('workspace.diagnose') }}</button></template>
      <UiEmptyState v-if="!connections.length" compact icon="link" :title="t('workspace.noConnections')" :body="t('states.empty.numbersBody')" />
      <div v-else class="min-w-0">
        <HqTable :caption="t('workspace.tabs.channels')" :columns="columns" :rows="connections" class="md:rounded-none md:border-0">
          <template #phone="{ row }"><HqRow :title="row.name" :lines="[[row.sub, ago(row.last)], row.failed && t('workspace.failed', { n: num(row.failed) })]"><template #end><UiChip :tone="connectionTone(row.status)">{{ statusWord(row.status) }}</UiChip></template></HqRow></template>
          <template #cell-name="{ row }"><span class="font-semibold"><bdi>{{ row.name }}</bdi></span> <bdi class="text-caption font-normal text-muted" dir="ltr">{{ row.sub }}</bdi></template>
          <template #cell-status="{ row }"><UiChip :tone="connectionTone(row.status)">{{ statusWord(row.status) }}</UiChip><span v-if="row.failed" class="ms-1.5 text-caption text-danger">{{ t('workspace.failed', { n: num(row.failed) }) }}</span></template>
          <template #cell-last="{ row }">{{ ago(row.last) }}</template>
        </HqTable>
      </div>
    </HqCard>

    <div class="grid gap-4 md:grid-cols-2">
      <HqCard :title="t('workspace.inbox')">
        <p>{{ t('workspace.inboxLine', { open: num(ws.inbox?.open), total: num(ws.inbox?.total) }, ws.inbox?.total ?? 0) }}</p>
        <p class="text-caption text-muted">{{ t('workspace.lastMessage', { when: ago(ws.inbox?.last_message_at) }) }}</p>
        <p class="mt-2">{{ ws.confirmation?.enabled ? t('workspace.confirmationOn', { template: ws.confirmation?.template_name ?? '' }) : t('workspace.confirmationOff') }}</p>
        <ul v-if="runs" class="mt-2 flex flex-wrap gap-1.5"><li v-for="(n, k) in ws.confirmations_30d" :key="k"><UiChip><bdi>{{ te(`workspace.runs.${k}`) ? t(`workspace.runs.${k}`) : k }} · {{ num(n) }}</bdi></UiChip></li></ul>
      </HqCard>
      <WsSetup :ws="ws" @go="emit('go', $event)" />
    </div>

    <HqCard :title="t('workspace.recent')">
      <template #end><button type="button" class="text-caption font-medium text-indigo hover:underline" @click="emit('go', 'timeline')">{{ t('workspace.tabs.timeline') }}</button></template>
      <p v-if="eventsFailed" class="text-muted">{{ t('states.error.timeline') }}</p>
      <UiSkeletonRows v-else-if="!events" shape="lines" :rows="4" />
      <p v-else-if="!events.length" class="text-muted">{{ t('timeline.none') }}</p>
      <ul v-else class="divide-y divide-line-soft"><li v-for="(e, i) in events" :key="i" class="py-2 first:pt-0 last:pb-0"><span :class="timelineTone(e.kind) === 'danger' ? 'text-danger' : ''">{{ kind(e.kind) }}</span> <bdi class="text-caption text-muted">{{ timelineDetail(e.kind, e.detail as Record<string, unknown>) }}</bdi><span class="block text-caption text-muted">{{ when(e.at) }}</span></li></ul>
    </HqCard>

    <template #side>
      <HqCard :title="t('billing.subscription')">
        <p v-if="billingFailed" class="text-muted">{{ t('billing.failed') }}</p>
        <UiSkeletonRows v-else-if="!billing" shape="lines" :rows="3" />
        <p v-else-if="!sub" class="text-muted">{{ t('billing.none') }}</p>
        <HqFacts v-else>
          <HqFact :label="t('billing.plan')"><bdi>{{ w.plan(sub.plan.key) }}</bdi> · {{ t(`billing.interval.${sub.interval}`) }}</HqFact>
          <HqFact :label="t('billing.billedIn')" :value="currencyLabel(billing.billing_currency?.currency ?? sub.currency, locale)" />
          <HqFact :label="t('workspace.status')"><UiChip :tone="chipOf(subscriptionTone(sub.status))">{{ t(`billing.status.${sub.status}`) }}</UiChip></HqFact>
          <HqFact :label="t(sub.trial ? 'billing.trialEnds' : 'billing.termEnds')" :value="day(sub.trial?.ends_at ?? sub.term_ends_at)" />
        </HqFacts>
        <button type="button" class="mt-2 text-caption font-medium text-indigo hover:underline" @click="emit('go', 'billing')">{{ t('workspace.openBilling') }}</button>
      </HqCard>
      <HqCard :title="t('workspace.features')">
        <template #end><button type="button" class="text-caption font-medium text-indigo hover:underline" @click="emit('go', 'features')">{{ t('workspace.allFeatures', { n: num(ws.features.length) }) }}</button></template>
        <HqFacts>
          <div v-for="f in features" :key="f.feature" class="flex items-center justify-between gap-3 py-2 first:pt-0.5 last:pb-0"><dt class="min-w-0">{{ w.name(f.feature) }}<span class="block text-caption text-muted">{{ w.why(f) }}</span></dt><dd><UiChip :tone="f.enabled ? 'ok' : 'mute'">{{ t(f.enabled ? 'workspace.on' : 'workspace.off') }}</UiChip></dd></div>
        </HqFacts>
      </HqCard>
      <HqCard :title="t('workspace.ids')"><p class="flex flex-col items-start gap-1.5"><HqCode :value="ws.slug" /><HqCode :value="ws.id" /></p></HqCard>
      <NotesPanel subject-type="workspace" :subject-id="ws.id" />
    </template>
  </WsTab>
</template>
