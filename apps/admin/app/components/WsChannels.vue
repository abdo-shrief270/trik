<script setup lang="ts">
import type { components } from '~/types/api'

/**
 * A workspace's numbers and stores (H5), and what went wrong on them: the last sends of a number with Meta's code, a
 * store's problem deliveries, confirmations that failed. Recipients are masked by the API; message text is never sent.
 * The limits sit beside it. Diagnostics needs its own permission; the connections do not.
 */
type Workspace = components['schemas']['AdminWorkspace']
type Diagnostics = components['schemas']['AdminDiagnostics']
type Quality = NonNullable<components['schemas']['AdminHealth']['numbers']>['items'][number]
const props = defineProps<{ ws: Workspace }>()
const emit = defineEmits<{ disconnect: [kind: 'numbers' | 'stores', id: string, label: string]; replay: []; go: [tab: 'features'] }>()
const { t, te, locale } = useI18n()
const session = useAdminSession()
const api = useAdminApi()
const { when, ago, day, num, count } = useWhen()
const statusWord = useStatusWord()

const mayDiagnose = computed(() => session.can('platform.diagnostics.view'))
const mayDisconnect = computed(() => session.can('platform.accounts.manage'))
const data = ref<Diagnostics | null>(null)
const failed = ref(false)
async function load(how?: unknown) {
  const quiet = how === 'quiet' // a live change: what is on the screen stays there meanwhile
  if (!mayDiagnose.value) return
  failed.value = false
  try {
    data.value = (await adminCall(() => api.GET('/admin/workspaces/{workspace}/diagnostics', { params: { path: { workspace: props.ws.id } } }))).data
  } catch {
    if (!quiet) failed.value = true
  }
}
useLive('channels', () => load('quiet'), { gap: 10_000 })
// what the provider last said about the numbers: part of Health, for those who may open it
const quality = ref<Quality[]>([])
onMounted(() => {
  load()
  if (session.can('platform.maintenance.manage')) adminCall(() => api.GET('/admin/health')).then((r) => (quality.value = (r.data.numbers?.items ?? []).filter((n) => n.workspace_id === props.ws.id))).catch(() => {})
})

const chosen = ref('')
const number = computed(() => data.value?.numbers.find((n) => n.id === chosen.value) ?? data.value?.numbers[0] ?? null)
const known = computed(() => props.ws.numbers.find((n) => n.id === number.value?.id) ?? null)
const section = ref('sends')
const sections = computed(() => (['sends', 'webhooks', 'confirmations'] as const).map((s) => ({ value: s, label: t(`diagnostics.sections.${s}`) })))
const diagnostics = useTemplateRef<HTMLElement>('diagnostics')
async function diagnose(kind: 'number' | 'store', id: string) {
  if (kind === 'number') chosen.value = id
  section.value = kind === 'number' ? 'sends' : 'webhooks'
  await nextTick()
  diagnostics.value?.scrollIntoView({ block: 'start', behavior: 'smooth' })
}
const onlyFailed = ref(true)
const sends = computed(() => (number.value?.sends ?? []).filter((s) => !onlyFailed.value || s.status === 'failed'))
const meaning = (code?: string | null) => (code && te(`meta.${code}`) ? t(`meta.${code}`) : '')
const topCode = computed(() => Object.entries(known.value?.failure_codes_24h ?? {}).sort((a, b) => b[1] - a[1])[0] ?? null)
const escalated = computed(() => data.value?.confirmations_30d?.escalated ?? 0)
const runs = computed(() => Object.values(data.value?.confirmations_30d ?? {}).reduce((s, n) => s + n, 0))
const waiting = computed(() => [...props.ws.numbers, ...props.ws.stores].reduce((s, c) => s + c.webhook_backlog, 0))
const sendTone = (status: string) => (status === 'failed' ? 'bad' : status === 'read' || status === 'delivered' ? 'ok' : 'mute')

const numberColumns = computed<HqColumn[]>(() => [
  { id: 'number', label: t('workspace.number'), primary: true },
  { id: 'status', label: t('workspace.status') },
  { id: 'connected_at', label: t('workspace.connected'), class: 'text-muted' },
  { id: 'last_message_at', label: t('workspace.last'), class: 'text-muted' },
  { id: 'sent_24h', label: t('workspace.sent24') },
  { id: 'webhook_backlog', label: t('workspace.backlog'), numeric: true },
  { id: 'actions', label: t('states.actions'), hideLabel: true, align: 'end' },
])
const storeColumns = computed<HqColumn[]>(() => [
  { id: 'store', label: t('workspace.store'), primary: true },
  { id: 'status', label: t('workspace.status') },
  { id: 'last_webhook_at', label: t('workspace.lastWebhook'), class: 'text-muted' },
  { id: 'backfill_status', label: t('workspace.backfill') },
  { id: 'problems', label: t('workspace.problems7') },
  { id: 'actions', label: t('states.actions'), hideLabel: true, align: 'end' },
])
const sendColumns = computed<HqColumn[]>(() => [
  { id: 'at', label: t('diagnostics.when'), class: 'text-muted unstacked:whitespace-nowrap' },
  { id: 'recipient', label: t('diagnostics.to'), primary: true },
  { id: 'what', label: t('diagnostics.what') },
  { id: 'status', label: t('workspace.status') },
  { id: 'code', label: t('diagnostics.code') },
])
const runColumns = computed<HqColumn[]>(() => [
  { id: 'at', label: t('diagnostics.when'), class: 'text-muted unstacked:whitespace-nowrap' },
  { id: 'status', label: t('workspace.status'), primary: true },
  { id: 'outcome', label: t('diagnostics.outcome') },
  { id: 'counts', label: t('diagnostics.sentCounts'), class: 'text-muted' },
])
const problems = computed(() => (data.value?.stores ?? []).flatMap((s) => s.problems.map((p, i) => ({ ...p, key: `${s.id}-${i}`, store: s.shop_domain }))))
const qualityTone = { green: 'ok', yellow: 'warn', red: 'bad', unknown: 'mute' } as const
</script>

<template>
  <WsTab>
    <HqCard :title="t('workspace.numbers')" flush>
      <UiEmptyState v-if="!ws.numbers.length" compact icon="phone" :title="t('workspace.noNumbers')" :body="t('states.empty.numbersBody')" />
      <div v-else class="min-w-0">
        <HqTable :caption="t('workspace.numbers')" :columns="numberColumns" :rows="ws.numbers" :stack-below="700" :current="mayDiagnose ? number?.id : undefined" class="md:rounded-none md:border-0">
          <template #phone="{ row }"><HqRow :title="row.verified_name ?? row.provider" :lines="[row.display_phone_number, `${t('workspace.last')}: ${ago(row.last_message_at)}`, [`${t('workspace.sent24')}: ${num(row.sent_24h)}`, t('workspace.failed', { n: num(row.failed_24h) }), `${t('workspace.backlog')}: ${num(row.webhook_backlog)}`]]"><template #end><UiChip :tone="connectionTone(row.status)">{{ statusWord(row.status) }}</UiChip></template><span class="inline-flex gap-2"><UiButton v-if="mayDiagnose" size="sm" variant="secondary" @click="diagnose('number', row.id)">{{ t('workspace.diagnose') }}</UiButton><UiButton v-if="row.status === 'active' && mayDisconnect" size="sm" variant="danger-quiet" @click="emit('disconnect', 'numbers', row.id, row.display_phone_number ?? row.id)">{{ t('actions.disconnect.short') }}</UiButton></span></HqRow></template>
          <template #cell-number="{ row }"><span class="font-semibold"><bdi>{{ row.verified_name ?? row.provider }}</bdi></span><span class="block text-caption font-normal text-muted"><bdi dir="ltr">{{ row.display_phone_number ?? '–' }}</bdi></span></template>
          <template #cell-status="{ row }"><UiChip :tone="connectionTone(row.status)">{{ statusWord(row.status) }}</UiChip></template>
          <template #cell-connected_at="{ row }">{{ row.connected_at ? day(row.connected_at) : t('workspace.notConnected') }}</template>
          <template #cell-last_message_at="{ row }">{{ ago(row.last_message_at) }}</template>
          <template #cell-sent_24h="{ row }">{{ num(row.sent_24h) }}<span class="block text-caption" :class="row.failed_24h ? 'text-danger' : 'text-muted'">{{ t('workspace.failed', { n: num(row.failed_24h) }) }}</span></template>
          <template #cell-webhook_backlog="{ row }"><span :class="row.webhook_backlog > 50 ? 'font-semibold text-warning' : ''">{{ num(row.webhook_backlog) }}</span></template>
          <template #cell-actions="{ row }">
            <span class="inline-flex gap-2"><UiButton v-if="mayDiagnose" size="sm" variant="secondary" @click="diagnose('number', row.id)">{{ t('workspace.diagnose') }}</UiButton><UiButton v-if="row.status === 'active' && mayDisconnect" size="sm" variant="danger-quiet" @click="emit('disconnect', 'numbers', row.id, row.display_phone_number ?? row.id)">{{ t('actions.disconnect.short') }}</UiButton></span>
          </template>
        </HqTable>
      </div>
    </HqCard>

    <section v-if="mayDiagnose" ref="diagnostics" class="scroll-mt-4 rounded-card border border-line bg-surface" :aria-label="t('diagnostics.title')">
      <header class="flex flex-wrap items-center gap-x-3 gap-y-2 border-b border-line px-4 py-3">
        <h2 class="text-title font-semibold">{{ t('diagnostics.title') }}<template v-if="number && section === 'sends'"> · <bdi dir="ltr">{{ number.display_phone_number ?? number.provider }}</bdi></template></h2>
        <p v-if="number && section === 'sends'" class="text-caption text-muted">{{ t('diagnostics.lastWebhook', { when: ago(number.last_webhook_at) }) }}</p>
        <UiSegmented v-model="section" class="md:ms-auto" :label="t('diagnostics.title')" :options="sections" size="sm" />
      </header>
      <UiErrorState v-if="failed" compact :message="t('states.error.diagnostics')" @retry="load" />
      <div v-else-if="!data" class="p-4" aria-busy="true"><span class="sr-only">{{ t('ui.loading') }}</span><UiSkeletonRows shape="lines" :rows="5" /></div>
      <template v-else-if="section === 'sends'">
        <dl v-if="known" class="grid grid-cols-2 border-b border-line md:grid-cols-4">
          <div class="px-4 py-3"><dt class="text-caption text-muted">{{ t('workspace.sent24') }}</dt><dd class="font-semibold tabular-nums">{{ num(known.sent_24h) }}</dd></div>
          <div class="px-4 py-3"><dt class="text-caption text-muted">{{ t('overview.dash.failed') }}</dt><dd class="font-semibold tabular-nums" :class="known.failed_24h ? 'text-danger' : ''">{{ num(known.failed_24h) }}<template v-if="known.sent_24h"> · {{ formatPercent(known.failed_24h / known.sent_24h, locale) }}</template></dd></div>
          <div class="px-4 py-3"><dt class="text-caption text-muted">{{ t('diagnostics.topCode') }}</dt><dd class="font-semibold"><template v-if="topCode"><bdi>{{ topCode[0] }}</bdi> · {{ t('diagnostics.times', { n: num(topCode[1]) }, topCode[1]) }}</template><template v-else>–</template></dd></div>
          <div class="px-4 py-3"><dt class="text-caption text-muted">{{ t('diagnostics.escalated') }}</dt><dd class="font-semibold tabular-nums">{{ t('diagnostics.of', { n: num(escalated), of: num(runs) }) }}</dd></div>
        </dl>
        <UiEmptyState v-if="!number?.sends.length" compact :title="t('diagnostics.noSends')" />
        <template v-else>
          <div class="px-4 py-2.5"><UiCheckbox v-model="onlyFailed" :label="t('diagnostics.onlyFailed')" /></div>
          <p v-if="!sends.length" class="px-4 pb-4 text-success">{{ t('overview.dash.noFailures') }}</p>
          <div v-else class="md:border-t md:border-line">
            <HqTable :caption="t('diagnostics.sections.sends')" :columns="sendColumns" :rows="sends.map((s, i) => ({ ...s, id: String(i) }))" class="md:rounded-none md:border-0">
              <template #phone="{ row }"><HqRow :end="when(row.at)" :lines="[row.error_code && meaning(row.error_code), row.template ? `${row.type} · ${row.template}` : row.type]"><template #title><bdi dir="ltr">{{ row.recipient }}</bdi></template><UiChip :tone="sendTone(row.status)">{{ te(`diagnostics.send.${row.status}`) ? t(`diagnostics.send.${row.status}`) : row.status }}</UiChip><HqCode v-if="row.error_code" :value="row.error_code" /></HqRow></template>
              <template #cell-at="{ row }">{{ when(row.at) }}</template>
              <template #cell-recipient="{ row }"><bdi class="font-normal" dir="ltr">{{ row.recipient }}</bdi></template>
              <template #cell-what="{ row }"><bdi>{{ row.template ? `${row.type} · ${row.template}` : row.type }}</bdi></template>
              <template #cell-status="{ row }"><UiChip :tone="sendTone(row.status)">{{ te(`diagnostics.send.${row.status}`) ? t(`diagnostics.send.${row.status}`) : row.status }}</UiChip></template>
              <template #cell-code="{ row }"><template v-if="row.error_code"><HqCode :value="row.error_code" /><span v-if="(row.attempts ?? 0) > 1" class="ms-1 text-caption text-muted">×{{ num(row.attempts) }}</span><span class="block text-caption text-muted">{{ meaning(row.error_code) }}</span></template><span v-else class="text-muted">–</span></template>
            </HqTable>
          </div>
          <p class="border-t border-line px-4 py-2.5 text-caption text-muted">{{ t('diagnostics.lastFifty') }}</p>
        </template>
      </template>
      <template v-else-if="section === 'webhooks'">
        <p v-if="!problems.length" class="p-4 text-success">{{ t('diagnostics.noProblems') }}</p>
        <ul v-else class="divide-y divide-line-soft">
          <li v-for="p in problems" :key="p.key" class="px-4 py-2.5">
            <p class="flex flex-wrap items-center gap-x-2.5 gap-y-1"><HqCode :value="p.topic" /><UiChip :tone="p.stuck ? 'warn' : 'bad'">{{ p.stuck ? t('diagnostics.stuck') : (p.outcome ?? t('diagnostics.error')) }}</UiChip><span class="text-caption text-muted"><bdi dir="ltr">{{ p.store }}</bdi> · {{ count('attempts', p.attempts) }} · {{ when(p.at) }}</span></p>
            <p v-if="p.error" class="mt-1 font-mono text-xs break-all text-danger" dir="ltr">{{ p.error }}</p>
          </li>
        </ul>
      </template>
      <template v-else>
        <p v-if="!data.confirmation_problems.length" class="p-4 text-success">{{ t('diagnostics.noConfirmationProblems') }}</p>
        <div v-else class="min-w-0">
          <HqTable :caption="t('diagnostics.sections.confirmations')" :columns="runColumns" :rows="data.confirmation_problems.map((r, i) => ({ ...r, id: String(i) }))" class="md:rounded-none md:border-0">
            <template #phone="{ row }"><HqRow :end="when(row.at)" :lines="[[row.outcome, t('diagnostics.runCounts', { m: count('messages', row.messages_sent), r: count('reminders', row.reminders_sent) })]]"><template #title><UiChip :tone="row.status === 'failed' ? 'bad' : 'warn'">{{ te(`workspace.runs.${row.status}`) ? t(`workspace.runs.${row.status}`) : row.status }}</UiChip></template></HqRow></template>
            <template #cell-at="{ row }">{{ when(row.at) }}</template>
            <template #cell-status="{ row }"><UiChip :tone="row.status === 'failed' ? 'bad' : 'warn'">{{ te(`workspace.runs.${row.status}`) ? t(`workspace.runs.${row.status}`) : row.status }}</UiChip></template>
            <template #cell-outcome="{ row }"><HqCode v-if="row.outcome" :value="row.outcome" /><span v-else class="text-muted">–</span></template>
            <template #cell-counts="{ row }">{{ t('diagnostics.runCounts', { m: count('messages', row.messages_sent), r: count('reminders', row.reminders_sent) }) }}</template>
          </HqTable>
        </div>
      </template>
    </section>

    <HqCard v-if="session.can('platform.maintenance.manage')" :title="t('workspace.parked')">
      <template #end><UiChip v-if="waiting" tone="warn">{{ t('workspace.waitingWebhooks', { n: num(waiting) }) }}</UiChip><UiButton size="sm" variant="secondary" @click="emit('replay')"><UiIcon name="refresh" :size="14" />{{ t('health.replay') }}</UiButton></template>
      <p class="text-caption text-muted">{{ t('health.replayHint') }}</p>
    </HqCard>

    <HqCard :title="t('workspace.stores')" flush>
      <UiEmptyState v-if="!ws.stores.length" compact icon="store" :title="t('workspace.noStores')" :body="t('states.empty.storesBody')" />
      <div v-else class="min-w-0">
        <HqTable :caption="t('workspace.stores')" :columns="storeColumns" :rows="ws.stores" :stack-below="700" class="md:rounded-none md:border-0">
          <template #phone="{ row }"><HqRow :title="row.name ?? row.platform" :lines="[row.shop_domain, `${t('workspace.lastWebhook')}: ${ago(row.last_webhook_at)}`, [t('workspace.errorsN', { n: num(row.errors_7d) }, row.errors_7d ?? 0), t('workspace.skippedWaiting', { s: num(row.skipped_7d), b: num(row.webhook_backlog) })]]"><template #end><UiChip :tone="connectionTone(row.status)">{{ statusWord(row.status) }}</UiChip></template><span class="inline-flex gap-2"><UiButton v-if="mayDiagnose" size="sm" variant="secondary" @click="diagnose('store', row.id)">{{ t('workspace.diagnose') }}</UiButton><UiButton v-if="row.status === 'active' && mayDisconnect" size="sm" variant="danger-quiet" @click="emit('disconnect', 'stores', row.id, row.shop_domain)">{{ t('actions.disconnect.short') }}</UiButton></span></HqRow></template>
          <template #cell-store="{ row }"><span class="font-semibold"><bdi>{{ row.name ?? row.platform }}</bdi></span><span class="block text-caption font-normal break-all text-muted"><bdi dir="ltr">{{ row.shop_domain }}</bdi></span></template>
          <template #cell-status="{ row }"><UiChip :tone="connectionTone(row.status)">{{ statusWord(row.status) }}</UiChip></template>
          <template #cell-last_webhook_at="{ row }">{{ ago(row.last_webhook_at) }}</template>
          <template #cell-backfill_status="{ row }">{{ row.backfill_status ?? '–' }}</template>
          <template #cell-problems="{ row }"><span :class="row.errors_7d ? 'text-danger' : ''">{{ t('workspace.errorsN', { n: num(row.errors_7d) }, row.errors_7d ?? 0) }}</span><span class="block text-caption text-muted">{{ t('workspace.skippedWaiting', { s: num(row.skipped_7d), b: num(row.webhook_backlog) }) }}</span></template>
          <template #cell-actions="{ row }"><span class="inline-flex gap-2"><UiButton v-if="mayDiagnose" size="sm" variant="secondary" @click="diagnose('store', row.id)">{{ t('workspace.diagnose') }}</UiButton><UiButton v-if="row.status === 'active' && mayDisconnect" size="sm" variant="danger-quiet" @click="emit('disconnect', 'stores', row.id, row.shop_domain)">{{ t('actions.disconnect.short') }}</UiButton></span></template>
        </HqTable>
      </div>
    </HqCard>

    <template #side>
      <LimitsCard :workspace-id="ws.id" :workspace-name="ws.name" :organization="ws.organization" />
      <HqCard v-if="quality.length" :title="t('workspace.provider')">
        <p class="text-caption text-muted">{{ t('workspace.providerHint') }}</p>
        <div v-for="n in quality" :key="n.number_id" class="mt-2.5 border-t border-line-soft pt-2.5">
          <p class="font-medium"><bdi>{{ n.label ?? n.display_phone_number ?? n.provider }}</bdi></p>
          <HqFacts>
            <HqFact :label="t('workspace.quality')"><UiChip :tone="qualityTone[n.quality]">{{ t(`health.quality.${n.quality}`) }}</UiChip></HqFact>
            <HqFact :label="t('workspace.tier')"><bdi dir="ltr">{{ n.messaging_tier ?? '–' }}</bdi></HqFact>
            <HqFact :label="t('workspace.checked')" :value="when(n.checked_at)" />
          </HqFacts>
          <p v-if="n.check_error" class="mt-1 text-caption break-words text-danger" dir="ltr">{{ n.check_error }}</p>
        </div>
      </HqCard>
    </template>
  </WsTab>
</template>
