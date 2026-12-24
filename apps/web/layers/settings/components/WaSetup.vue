<script setup lang="ts">
import type { SettingsColumn } from '../utils/phoneTable'
import { RETURN_PARAMS, accountKey, accountTone, alertTone, limitReached, numberColor, numberName, numberPhone, openAlerts, qualityKey, qualityTone, readPending, sortNumbers, tierUsage, type NumberAlert, type NumberHealth, type WaNumber } from '../utils/whatsappSetup'
import type { EditorSide } from '../utils/whatsappTemplates'

/**
 * S8 and S9, Settings › WhatsApp where "Connect WhatsApp" is on (the `whatsapp_onboarding` feature): the numbers with
 * their health (one opens in the end panel), WhatsApp's alerts, the test number, and the templates with the ready ones
 * beside them. The tab is in the URL (?tab=; the older ?tab=library leads to the ready templates).
 */
const { t, locale } = useI18n()
const route = useRoute()
const router = useRouter()
const toast = useToast()
const session = useSessionStore()
const { can } = usePermissions()
const { optIn } = useFeatures()
const { numbers, active, limit, loaded, failed, reload } = useWhatsAppNumbers()
const { nameOf: teamNameOf, reload: reloadTeams } = useTeams()

const canManage = computed(() => can('whatsapp.numbers.manage'))
const canTemplates = computed(() => can('whatsapp.templates.view'))
onMounted(() => {
  void reload()
  void reloadTeams()
})

const sorted = computed(() => sortNumbers(numbers.value))
const real = computed(() => numbers.value.filter((n) => !n.test))
const testNumber = computed(() => active.value.find((n) => n.test) ?? null)
const full = computed(() => limitReached(limit.value))

// ---- tabs
const templateCount = ref<number | null>(null)
const tab = computed(() => (canTemplates.value && (route.query.tab === 'templates' || route.query.tab === 'library') ? 'templates' : 'numbers'))
const tabs = computed(() => [
  { id: 'numbers', label: t('whatsapp.tabs.numbers'), count: real.value.length },
  ...(canTemplates.value ? [{ id: 'templates', label: t('whatsapp.tabs.templates'), ...(templateCount.value === null ? {} : { count: templateCount.value }) }] : []),
])
const mayLeave = useWorkspaceLeave()
async function go(id: string) {
  // the other tab takes the open form away (the number's, the template editor's): the address stays on this page, so the router doesn't ask
  if (!(await mayLeave())) return
  await open(undefined, true)
  await router.replace({ query: { ...route.query, tab: id === 'numbers' ? undefined : id, template: undefined } })
}
const canEditTemplates = computed(() => can('whatsapp.templates.manage'))
const side = ref<EditorSide | null>(null)
watch(tab, () => { side.value = null })

// ---- connect: open on a first run, on a provider return, or when asked
const returning = RETURN_PARAMS.some((k) => typeof route.query[k] === 'string')
const connectOpen = ref(returning || route.query.connect === '1')
const connecting = ref(false)
const showConnect = computed(() => canManage.value && (connectOpen.value || connecting.value || (loaded.value && !failed.value && !real.value.some((n) => n.status === 'active'))))
function onConnected() {
  connecting.value = true
  connectOpen.value = true
}
function closeConnect() {
  connectOpen.value = false
  connecting.value = false
  if (route.query.connect) void router.replace({ query: { ...route.query, connect: undefined } })
}
// a signup left half-way in this browser (the person came back by hand): say so on the card's first step
const resumable = ref(false)
onMounted(() => (resumable.value = !returning && !!readPending(window.sessionStorage, session.workspaceId ?? '')))

// ---- one number's dialogs
const { item: openId, panel, dirty: formDirty, open } = useDirtyPanel<string>()
const opened = computed(() => numbers.value.find((n) => n.id === openId.value) ?? null)
const openNumber = (id: string | null) => open(id ?? undefined)
// an alert's email links to its number (?number=<id>)
const wanted = typeof route.query.number === 'string' ? route.query.number : null
if (wanted) void openNumber(wanted)
async function newTemplate() {
  if (route.query.template === 'new' || !(await mayLeave())) return
  await router.replace({ query: { ...route.query, template: 'new' } })
}
const testing = ref<WaNumber | null>(null)
const testOpen = computed({ get: () => !!testing.value, set: (v) => { if (!v) testing.value = null } })
const ownApp = computed(() => canManage.value && optIn('own_meta_app'))
const ownTarget = ref<string | null>(null)
const disconnecting = ref<WaNumber | null>(null)
const disconnectOpen = computed({ get: () => !!disconnecting.value, set: (v) => { if (!v) disconnecting.value = null } })
const disconnectBusy = ref(false)
async function disconnect() {
  const n = disconnecting.value
  if (!n?.id) return
  disconnectBusy.value = true
  try {
    await call(useApi().DELETE('/whatsapp/numbers/{number}', { params: { ...inWorkspace(), path: { number: n.id } } }))
    toast.success(t('whatsapp.disconnected', { number: numberName(n) }))
    disconnecting.value = null
    await open(undefined, true)
    await reload()
  } catch (e) {
    toast.error(t(e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic'))
  } finally {
    disconnectBusy.value = false
  }
}

// ---- health: every connected number's, for the table, the alerts and the panel. A live alert reads it again; a
// slow poll while live updates are down.
const health = ref<Record<string, NumberHealth>>({})
const healthFailed = ref<Record<string, boolean>>({})
const refreshing = ref(false)
const watched = computed(() => active.value.filter((n) => n.id && !n.test).map((n) => n.id!))
async function loadHealth() {
  await Promise.all(watched.value.map(async (id) => {
    try {
      const data = (await call(useApi().GET('/whatsapp/numbers/{number}/health', { params: { ...inWorkspace(), path: { number: id } } }))).data
      health.value = { ...health.value, [id]: data }
      healthFailed.value = { ...healthFailed.value, [id]: false }
    } catch {
      healthFailed.value = { ...healthFailed.value, [id]: !health.value[id] }
    }
  }))
}
watch(() => watched.value.join(), () => void loadHealth(), { immediate: true })
async function refreshHealth(id: string) {
  if (refreshing.value) return
  refreshing.value = true
  try {
    const data = (await call(useApi().POST('/whatsapp/numbers/{number}/health', { params: { ...inWorkspace(), path: { number: id } } }))).data
    health.value = { ...health.value, [id]: data }
    toast.success(t('whatsapp.health.refreshed'))
  } catch (e) {
    toast.error(t(e instanceof ApiError && e.status === 429 ? 'whatsapp.health.refreshWait' : e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic'))
  } finally {
    refreshing.value = false
  }
}
const bump = settle(() => {
  void loadHealth()
  void reload()
}, 600)
onRealtime((e) => (e.type === 'whatsapp.number_alert' || e.type === 'whatsapp.number_receiving' || e.type === 'resync') && bump())
let poll: ReturnType<typeof setInterval> | undefined
onMounted(() => (poll = setInterval(() => !realtimeConnected.value && document.visibilityState === 'visible' && bump(), 60_000)))
onBeforeUnmount(() => clearInterval(poll))

// ---- alerts of every number, newest first; dismissing hides one for this person, on all their devices (#556)
const alerts = computed(() => openAlerts(active.value, health.value))
function alertText(a: NumberAlert, n: WaNumber): string {
  const d = (a.data ?? {}) as Record<string, unknown>
  const num = (v: unknown) => formatNumber(typeof v === 'number' ? v : 0, locale.value)
  const q = (v: unknown) => t(`whatsapp.health.quality.${qualityKey(typeof v === 'string' ? v : '')}`)
  return t(`whatsapp.health.alerts.${a.kind}.body`, { used: num(d.used), limit: num(d.limit), from: q(d.from), to: q(d.to), name: typeof d.verified_name === 'string' ? d.verified_name : n.verified_name ?? '' })
}
const dismissing = ref<string | null>(null)
async function dismiss(n: WaNumber, a: NumberAlert) {
  dismissing.value = a.id
  try {
    await call(useApi().POST('/whatsapp/numbers/{number}/alerts/{alert}/dismiss', { params: { ...inWorkspace(), path: { number: n.id!, alert: a.id } } }))
    const h = health.value[n.id!]
    if (h) health.value = { ...health.value, [n.id!]: { ...h, alerts: (h.alerts ?? []).map((x) => (x.id === a.id ? { ...x, dismissed: true } : x)) } }
  } catch (e) {
    toast.error(t(e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic'))
  } finally {
    dismissing.value = null
  }
}

// ---- the table
const summaryOf = (n: WaNumber) => health.value[n.id ?? ''] ?? n.health ?? null
const usageOf = (n: WaNumber) => tierUsage(health.value[n.id ?? ''] ?? { messaging_tier: n.health?.messaging_tier })
const DOT = { success: 'bg-success', warning: 'bg-warning', danger: 'bg-danger', neutral: 'bg-muted' } as Record<string, string>
const idle = (n: object) => !!(n as WaNumber).test || (n as WaNumber).status !== 'active'
const columns = computed<SettingsColumn[]>(() => [
  { id: 'number', label: t('settingsUi.whatsapp.number'), primary: true },
  { id: 'team', phoneLabel: true, label: t('settingsUi.whatsapp.team') },
  { id: 'quality', phone: 'block', phoneEmpty: idle, label: t('whatsapp.health.qualityLabel') },
  { id: 'used', phone: 'block', phoneEmpty: idle, label: t('settingsUi.whatsapp.used') },
  { id: 'account', phone: 'foot', label: t('whatsapp.health.accountLabel') },
  { id: 'messages', phone: 'foot', phoneEmpty: idle, label: t('settingsUi.whatsapp.messages') },
])

const limitText = computed(() => {
  const l = limit.value
  if (typeof l?.limit !== 'number') return ''
  const args = { used: formatNumber(l.used ?? 0, locale.value), limit: formatNumber(l.limit, locale.value), plan: l.plan ?? '' }
  return t(l.plan ? 'whatsapp.list.limitPlan' : 'whatsapp.list.limit', args, l.limit)
})
</script>

<template>
  <SettingsFrame v-model:aside-open="panel" :subtitle="t(tab === 'templates' ? 'whatsapp.templates.sub' : 'settingsUi.whatsapp.sub')" wide permission="whatsapp.numbers.view" :panel="tab === 'numbers'" :aside-label="t('settingsUi.whatsapp.number')">
    <template #actions>
      <UiButton v-if="tab === 'numbers' && canManage && !showConnect && numbers.length" data-add-number @click="connectOpen = true"><UiIcon name="plus" :size="16" />{{ t('whatsapp.list.add') }}</UiButton>
      <UiButton v-if="tab === 'templates' && canEditTemplates" data-new-template @click="newTemplate"><UiIcon name="plus" :size="16" />{{ t('whatsapp.templates.new') }}</UiButton>
    </template>
    <template v-if="tabs.length > 1" #tabs><UiTabs id="wa" :model-value="tab" :label="t('whatsapp.tabs.label')" :tabs="tabs" @update:model-value="go($event ?? 'numbers')" /></template>

    <div v-if="tab === 'numbers'" :id="tabPanelId('wa', 'numbers')" :role="tabs.length > 1 ? 'tabpanel' : undefined" :aria-labelledby="tabs.length > 1 ? tabDomId('wa', 'numbers') : undefined" class="flex flex-col gap-4">
      <div v-if="!loaded" class="flex flex-col gap-4"><UiSkeleton v-for="n in 2" :key="n" class="h-40 w-full !rounded-card" /></div>
      <UiErrorState v-else-if="failed && !numbers.length" :message="t('whatsapp.list.failed')" @retry="reload" />
      <template v-else>
        <WaOwnAppNotice :numbers="active" :can-manage="canManage" @open="ownTarget = $event" />
        <WaConnectFlow
          v-if="showConnect"
          :limit="limit"
          :closable="real.some((n) => n.status === 'active')"
          :has-test-number="!!testNumber"
          @connected="onConnected"
          @close="closeConnect"
          @templates="closeConnect(); go('templates')"
        />
        <p v-if="showConnect && resumable && !connecting" class="-mt-2 text-caption text-muted">{{ t('whatsapp.onboard.resumable') }}</p>
        <p v-if="showConnect && ownApp && !connecting" class="-mt-2 text-caption text-muted">
          {{ t('whatsapp.ownApp.offer') }}
          <button type="button" class="relative font-semibold text-indigo hit-44 hover:underline" data-own-app-new @click="ownTarget = 'new'">{{ t('whatsapp.ownApp.offerAction') }}</button>
        </p>
        <UiEmptyState v-if="!canManage && !numbers.length" icon="phone" :title="t('whatsapp.list.noneTitle')" :body="t('whatsapp.list.noneReadOnly')" />

        <SettingsCard v-if="numbers.length" :title="t('whatsapp.numbers')">
          <template v-if="limitText" #description>
            <span data-limit :class="full ? 'font-medium text-warning' : ''">{{ limitText }}.</span> {{ t('settingsUi.whatsapp.testFree') }}
            <NuxtLink v-if="limit?.source === 'plan' && can('billing.subscription.view')" to="/settings/billing" class="text-indigo hover:underline">{{ t('settingsUi.seePlans') }}</NuxtLink>
          </template>
          <SettingsTable :caption="t('whatsapp.numbers')" :columns="columns" :rows="sorted" :stack-below="700" clickable :current="openId" @row-click="openNumber($event.id ?? null)">
            <template #cell-number="{ row }">
              <span class="flex min-w-0 items-center gap-2.5" :data-number="row.id">
                <span class="size-2 shrink-0 rounded-pill" :style="{ backgroundColor: numberColor(row.color) }" aria-hidden="true" />
                <span class="min-w-0">
                  <button type="button" class="relative block max-w-full truncate text-start font-medium hit-44 hover:text-indigo" data-edit-number @click="openNumber(row.id ?? null)"><bdi :dir="row.label ? 'auto' : 'ltr'">{{ numberName(row) }}</bdi></button>
                  <span v-if="row.label" class="block text-caption font-normal text-muted" dir="ltr">{{ numberPhone(row) }}</span>
                </span>
              </span>
            </template>
            <template #phone-quality="{ row }">
              <span class="inline-flex items-center gap-1.5"><span class="size-2 rounded-pill" :class="DOT[qualityTone(summaryOf(row)?.quality_rating)]" aria-hidden="true" />{{ t('whatsapp.health.qualityLabel') }}: {{ t(`whatsapp.health.quality.${qualityKey(summaryOf(row)?.quality_rating)}`) }}</span>
            </template>
            <template #phone-used="{ row }">
              <span class="flex items-center justify-between gap-2">{{ t('settingsUi.whatsapp.used') }}<bdi class="font-medium text-ink">{{ typeof usageOf(row).limit === 'number' ? t('whatsapp.health.usedOf', { used: formatNumber(usageOf(row).used, locale), limit: formatNumber(usageOf(row).limit!, locale) }) : t('whatsapp.health.usedOnly', { used: formatNumber(usageOf(row).used, locale) }, usageOf(row).used) }}</bdi></span>
              <UiProgress v-if="typeof usageOf(row).limit === 'number'" class="mt-1" :value="Math.round(Math.min(usageOf(row).share ?? 0, 1) * 100)" :tone="usageOf(row).level === 'near' ? 'warning' : usageOf(row).level === 'full' ? 'danger' : undefined" :label="t('settingsUi.whatsapp.used')" />
            </template>
            <template #cell-team="{ row }"><span :class="teamNameOf(row.default_team_id) ? '' : 'text-muted'">{{ teamNameOf(row.default_team_id) ?? t('whatsapp.list.noTeam') }}</span></template>
            <template #cell-quality="{ row }">
              <span v-if="row.test || row.status !== 'active'" class="text-muted">—</span>
              <span v-else class="inline-flex items-center gap-1.5 font-medium" :data-quality="qualityKey(summaryOf(row)?.quality_rating)"><span class="size-2 rounded-pill" :class="DOT[qualityTone(summaryOf(row)?.quality_rating)]" aria-hidden="true" />{{ t(`whatsapp.health.quality.${qualityKey(summaryOf(row)?.quality_rating)}`) }}</span>
            </template>
            <template #cell-used="{ row }">
              <span v-if="row.test" class="text-caption text-muted">{{ t('settingsUi.whatsapp.never') }}</span>
              <span v-else-if="row.status !== 'active'" class="text-muted">—</span>
              <span v-else class="block min-w-28">
                <span class="text-caption">{{ typeof usageOf(row).limit === 'number' ? t('whatsapp.health.usedOf', { used: formatNumber(usageOf(row).used, locale), limit: formatNumber(usageOf(row).limit!, locale) }) : t('whatsapp.health.usedOnly', { used: formatNumber(usageOf(row).used, locale) }, usageOf(row).used) }}</span>
                <UiProgress v-if="typeof usageOf(row).limit === 'number'" class="mt-1" :value="Math.round(Math.min(usageOf(row).share ?? 0, 1) * 100)" :tone="usageOf(row).level === 'near' ? 'warning' : usageOf(row).level === 'full' ? 'danger' : undefined" :label="t('settingsUi.whatsapp.used')" />
              </span>
            </template>
            <template #cell-account="{ row }">
              <UiChip v-if="row.test" data-test-badge>{{ t('whatsapp.list.test') }}</UiChip>
              <UiChip v-else-if="row.status !== 'active'">{{ t('whatsapp.status.disconnected') }}</UiChip>
              <UiChip v-else :tone="CHIP[accountTone(summaryOf(row)?.account_status)] ?? 'mute'">{{ t(`whatsapp.health.account.${accountKey(summaryOf(row)?.account_status)}`) }}</UiChip>
            </template>
            <template #cell-messages="{ row }">
              <UiChip v-if="row.needs_own_app" tone="bad" data-webhook="missing">{{ t('whatsapp.ownApp.chip.missing') }}</UiChip>
              <UiChip v-else-if="row.own_app?.state === 'waiting'" tone="warn" data-webhook="waiting">{{ t('whatsapp.ownApp.chip.waiting') }}</UiChip>
              <UiChip v-else-if="row.webhook_verified_at" tone="ok" data-webhook="verified">{{ t('settingsUi.whatsapp.arrive') }}</UiChip>
              <UiChip v-else-if="row.status === 'active' && !row.test" tone="warn" data-webhook="unverified">{{ t('settingsUi.whatsapp.unchecked') }}</UiChip>
              <span v-else class="text-muted">—</span>
            </template>
          </SettingsTable>
        </SettingsCard>

        <SettingsCard v-if="alerts.length" :title="t('settingsUi.whatsapp.alerts')" :description="t('settingsUi.whatsapp.alertsSub')" data-alerts>
          <template #actions><NuxtLink to="/settings/whatsapp-problems" class="text-indigo hover:underline">{{ t('whatsapp.onboard.problemsGuide') }}</NuxtLink><UiChip tone="bad">{{ t('settingsUi.whatsapp.openAlerts', { n: formatNumber(alerts.length, locale) }) }}</UiChip></template>
          <div v-for="{ alert, number: n } in alerts" :key="alert.id" class="flex flex-wrap items-start gap-x-3 gap-y-1.5 px-4 py-3">
            <UiChip :tone="CHIP[alertTone(alert.kind)] ?? 'warn'">{{ t(`whatsapp.health.alerts.${alert.kind}.title`) }}</UiChip>
            <p class="min-w-0 flex-1 basis-60"><bdi class="font-medium">{{ numberName(n) }}</bdi> · {{ alertText(alert, n) }}<span v-if="alert.created_at" class="block text-caption text-muted">{{ relativeTime(alert.created_at, locale) }}</span></p>
            <UiButton v-if="alert.kind === 'quality_dropped' && canTemplates" size="sm" variant="secondary" @click="go('templates')">{{ t('settingsUi.whatsapp.seeTemplates') }}</UiButton>
            <UiButton icon="x" size="sm" variant="ghost" :loading="dismissing === alert.id" :label="`${t('ui.dismiss')}: ${t(`whatsapp.health.alerts.${alert.kind}.title`)}`" @click="dismiss(n, alert)" />
          </div>
        </SettingsCard>

        <WaTestNumber v-if="canManage || testNumber" :number="testNumber" :can-manage="canManage" @created="reload" />
      </template>
    </div>
    <WaTemplates v-else :id="tabPanelId('wa', 'templates')" v-model:side="side" role="tabpanel" :aria-labelledby="tabDomId('wa', 'templates')" :numbers="active" @count="templateCount = $event" />

    <UiModal v-model="testOpen" size="md" :title="t('whatsapp.testMessage.title')">
      <p class="mb-4 text-muted">{{ t('whatsapp.testMessage.body') }}</p>
      <WaTestMessage v-if="testing" :number="testing" />
      <template #footer><UiButton variant="secondary" @click="testing = null">{{ t('ui.close') }}</UiButton></template>
    </UiModal>
    <WaOwnApp v-if="ownApp" v-model="ownTarget" :numbers="numbers" :limit="limit" @refresh="reload" />
    <UiModal v-model="disconnectOpen" size="sm" :title="t('whatsapp.disconnectTitle', { number: disconnecting ? numberName(disconnecting) : '' })">
      <p>{{ t('whatsapp.disconnectBody') }}</p>
      <template #footer>
        <UiButton variant="secondary" :disabled="disconnectBusy" @click="disconnecting = null">{{ t('ui.cancel') }}</UiButton>
        <UiButton variant="danger" :loading="disconnectBusy" @click="disconnect">{{ t('whatsapp.disconnect') }}</UiButton>
      </template>
    </UiModal>

    <template v-if="tab === 'numbers' ? opened : side" #aside>
      <WaNumberPanel
        v-if="tab === 'numbers' && opened" :key="opened.id" :number="opened" :can-manage="canManage" :health="health[opened.id ?? ''] ?? null" :failed="!!healthFailed[opened.id ?? '']" :refreshing="refreshing"
        :own-app="ownApp" @close="openNumber(null)" @refresh="refreshHealth(opened.id!)" @saved="reload" @dirty="formDirty = $event" @test="testing = opened" @disconnect="disconnecting = opened" @own-app="ownTarget = opened.id ?? null"
      />
      <WaTemplateSide v-else-if="side" :side="side" />
    </template>
  </SettingsFrame>
</template>
